<?php declare(strict_types=1);

namespace Plugin\Auth;

use InvalidArgumentException;
use Plugin\Data\Model;
use Result;

/**
 * OAuth 2.1 authorization server for public clients (PKCE S256 only). Owns the protocol; storage
 * goes through the application's models named in `oauth.models` (concrete OAuthClient, OAuthCode
 * and OAuthToken). The application signs the user in, shows the consent page and mounts the routes.
 * Config, models, routes and MCP wiring: doc/oauth.md.
 *
 * @phpstan-type Config array{
 *   issuer:string,resource:string,scopes:list<string>,models:array<string,string>,
 *   endpoints?:array<string,string>,ttl?:array<string,int>
 * }
 * @phpstan-type AuthorizationRequest array{
 *   client_id:string,client_name:string,redirect_uri:string,scope:string,state:?string,
 *   code_challenge:string,resource:string
 * }
 * @phpstan-type TokenResponse array{
 *   access_token:string,token_type:string,expires_in:int,refresh_token:string,scope:string
 * }
 */
final class OAuth {
	public const CODE_TTL = 60;
	public const ACCESS_TTL = 3600;
	public const REFRESH_TTL = 2592000;

	private const GRANT_TYPES = ['authorization_code', 'refresh_token'];
	private const RESPONSE_TYPES = ['code'];
	private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];
	private const ENDPOINT_PATHS = [
		'authorization' => '/oauth/authorize', 'token' => '/oauth/token',
		'register' => '/oauth/register', 'revoke' => '/oauth/revoke',
	];
	private const MAX_REDIRECT_URIS = 10;
	private const MAX_REDIRECT_URI_LENGTH = 2000;
	private const MAX_CLIENT_NAME_LENGTH = 100;
	private const SECRET_BYTES = 32;
	private const ID_BYTES = 16;
	// RFC 7636 section 4.2: a S256 challenge is always 43 base64url characters.
	private const CHALLENGE_PATTERN = '/^[A-Za-z0-9_-]{43}$/D';
	private const VERIFIER_PATTERN = '/^[A-Za-z0-9._~-]{43,128}$/D';
	private const REDIRECT_URI_PATTERN = '/^[\x21-\x7E]+$/D';
	private const CLIENT_NAME_FORBIDDEN_PATTERN = '/[\p{C}<>]/u';
	// A browser and parse_url() read an odd host (a backslash in it) differently: only plain names pass.
	private const HOST_PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/Di';
	private const REDIRECT_URI_RULE = 'redirect_uris need https (loopback may use http), no fragment or credentials';
	private const LOOPBACK_PORT_PATTERN = '~^(http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::\d+)?(?=[/?]|$)~Di';

	/** @return array<string,mixed> RFC 8414 */
	public static function metadata(): array {
		$config = self::config();
		return [
			'issuer' => $config['issuer'],
			'authorization_endpoint' => self::endpoint('authorization'),
			'token_endpoint' => self::endpoint('token'),
			'registration_endpoint' => self::endpoint('register'),
			'revocation_endpoint' => self::endpoint('revoke'),
			'response_types_supported' => self::RESPONSE_TYPES,
			'grant_types_supported' => self::GRANT_TYPES,
			'code_challenge_methods_supported' => ['S256'],
			'token_endpoint_auth_methods_supported' => ['none'],
			'revocation_endpoint_auth_methods_supported' => ['none'],
			'scopes_supported' => $config['scopes'],
			// RFC 9207: clients may insist on `iss` in every authorization response; we always send it.
			'authorization_response_iss_parameter_supported' => true,
		];
	}

	/**
	 * RFC 7591 for public clients.
	 * @param array<mixed> $request
	 * @return Result<array<string,mixed>>
	 */
	public static function register(array $request): Result {
		$Checked = self::checkClient($request);
		if ($Checked->err !== null) {
			return $Checked;
		}
		/** @var array{client_name:string,redirect_uris:list<string>} $client */
		$client = $Checked->res;
		$client_id = self::randomToken(self::ID_BYTES);
		self::model('client', OAuthClient::class)::create([
			'client_id' => $client_id, 'client_name' => $client['client_name'], 'redirect_uris' => $client['redirect_uris'],
		])->unwrap();
		return ok(['client_id' => $client_id, 'client_id_issued_at' => time()] + $client);
	}

	/**
	 * Store the client a Client ID Metadata Document describes, or refresh it. The document's URL is the
	 * client_id. The application fetches the document, safely (doc/oauth.md), before {@see authorize}.
	 * @param array<mixed> $document
	 * @return Result<array<string,mixed>>
	 */
	public static function registerDocument(string $url, array $document): Result {
		if (($document['client_id'] ?? null) !== $url) {
			return self::fail('invalid_client_metadata', 'client_id must be the URL of the document');
		}
		if (self::text($document, 'client_name') === null) {
			return self::fail('invalid_client_metadata', 'client_name is required');
		}
		$Checked = self::checkClient($document);
		if ($Checked->err !== null) {
			return $Checked;
		}
		/** @var array{client_name:string,redirect_uris:list<string>} $client */
		$client = $Checked->res;
		$row = ['client_name' => $client['client_name'], 'redirect_uris' => $client['redirect_uris']];
		$model = self::model('client', OAuthClient::class);
		$Client = $model::get($url);
		($Client->exists() ? $Client->save($row) : $model::create(['client_id' => $url] + $row))->unwrap();
		return ok(['client_id' => $url] + $client);
	}

	/**
	 * What a client says about itself, checked and reduced to what this server supports.
	 * @param array<mixed> $request
	 * @return Result<array<string,mixed>>
	 */
	private static function checkClient(array $request): Result {
		$uris = $request['redirect_uris'] ?? null;
		if (!is_array($uris) || $uris === [] || !array_is_list($uris) || sizeof($uris) > self::MAX_REDIRECT_URIS) {
			return self::fail('invalid_redirect_uri', 'redirect_uris must be a non-empty list');
		}
		// An app may list an address of its own scheme beside those it can use here; the answer names what was kept.
		$redirect_uris = array_values(array_filter($uris, static fn(mixed $uri): bool => is_string($uri) && self::isValidRedirectUri($uri)));
		if ($redirect_uris === []) {
			return self::fail('invalid_redirect_uri', self::REDIRECT_URI_RULE);
		}
		$name = $request['client_name'] ?? '';
		if (!is_string($name) || mb_strlen($name) > self::MAX_CLIENT_NAME_LENGTH
			|| preg_match(self::CLIENT_NAME_FORBIDDEN_PATTERN, $name) !== 0) {
			return self::fail('invalid_client_metadata', 'client_name must be plain text up to 100 characters');
		}
		$grant_types = self::choice($request['grant_types'] ?? null, self::GRANT_TYPES);
		$response_types = self::choice($request['response_types'] ?? null, self::RESPONSE_TYPES);
		if (!self::isPublic($request) || $grant_types === null || $response_types === null) {
			return self::fail('invalid_client_metadata', 'Only public clients with the authorization code flow');
		}
		$client = [
			'client_name' => $name, 'redirect_uris' => $redirect_uris, 'token_endpoint_auth_method' => 'none',
			'grant_types' => $grant_types, 'response_types' => $response_types,
		];
		return ok($client);
	}

	/**
	 * Validate an authorization request. Until the client and redirect_uri are verified a failure
	 * must not be redirected (it could send the user to an attacker); afterwards `redirect_url` is set.
	 * @param array<mixed> $query
	 * @return Result<AuthorizationRequest>
	 */
	public static function authorize(array $query): Result {
		$client_id = self::text($query, 'client_id');
		$Client = $client_id === null ? null : self::model('client', OAuthClient::class)::get($client_id);
		if ($Client === null || !$Client->exists()) {
			return self::fail('invalid_request', 'Unknown or missing client_id');
		}
		$redirect_uri = self::text($query, 'redirect_uri');
		if ($redirect_uri === null || !self::isRegisteredRedirect($redirect_uri, $Client['redirect_uris'])) {
			return self::fail('invalid_request', 'redirect_uri is not registered for this client');
		}
		$state = self::text($query, 'state');
		$Checked = self::checkAuthorization($query);
		if ($Checked->err !== null) {
			/** @var array{description:string} $failure */
			$failure = $Checked->res;
			$params = ['error' => $Checked->err, 'error_description' => $failure['description'], 'state' => $state];
			return self::fail($Checked->err, $failure['description'], self::redirectUrl($redirect_uri, $params));
		}
		/** @var array{scope:string,code_challenge:string} $checked */
		$checked = $Checked->res;
		$validated = [
			'client_id' => $Client['client_id'], 'client_name' => $Client['client_name'],
			'redirect_uri' => $redirect_uri, 'scope' => $checked['scope'], 'state' => $state,
			'code_challenge' => $checked['code_challenge'], 'resource' => self::config()['resource'],
		];
		return ok($validated);
	}

	/**
	 * The user agreed: issue a one-time code and return the URL to send the user agent to.
	 * @param AuthorizationRequest $request
	 */
	public static function approve(array $request, string $subject): string {
		$code = self::randomToken(self::SECRET_BYTES);
		$row = [
			'code_hash' => self::hash($code), 'grant_id' => self::randomToken(self::ID_BYTES),
			'client_id' => $request['client_id'], 'subject' => $subject, 'redirect_uri' => $request['redirect_uri'],
			'scope' => $request['scope'], 'resource' => $request['resource'],
			'code_challenge' => $request['code_challenge'],
			'expires_at' => time() + (self::config()['ttl']['code'] ?? self::CODE_TTL),
		];
		self::model('code', OAuthCode::class)::create($row)->unwrap();
		return self::redirectUrl($request['redirect_uri'], ['code' => $code, 'state' => $request['state']]);
	}

	/** @param AuthorizationRequest $request */
	public static function deny(array $request): string {
		$params = ['error' => 'access_denied', 'state' => $request['state']];
		return self::redirectUrl($request['redirect_uri'], $params);
	}

	/**
	 * @param array<mixed> $form
	 * @return Result<TokenResponse>
	 */
	public static function token(array $form): Result {
		$client_id = self::text($form, 'client_id');
		if ($client_id === null) {
			return self::fail('invalid_request', 'Missing client_id');
		}
		if (!self::model('client', OAuthClient::class)::get($client_id)->exists()) {
			return self::fail('invalid_client', 'Unknown client_id');
		}
		return match (self::text($form, 'grant_type')) {
			'authorization_code' => self::exchangeCode($client_id, $form),
			'refresh_token' => self::rotateRefresh($client_id, $form),
			default => self::fail('unsupported_grant_type', 'Use authorization_code or refresh_token'),
		};
	}

	/** RFC 7009: unknown, expired and already revoked tokens succeed silently. */
	public static function revoke(string $token): void {
		$Token = self::model('token', OAuthToken::class)::get(self::hash($token));
		if (!$Token->exists()) {
			return;
		}
		if ($Token['kind'] === OAuthToken::KIND_REFRESH) {
			$Token::revokeGrant($Token['grant_id']);
			return;
		}
		$Token->revoke();
	}

	/**
	 * Only an unexpired, unrevoked access token issued for the configured resource counts.
	 * @return array{subject:string,scopes:list<string>,client_id:string}|null
	 */
	public static function verify(string $token): ?array {
		$Token = self::model('token', OAuthToken::class)::get(self::hash($token));
		if (!$Token->exists() || $Token['kind'] !== OAuthToken::KIND_ACCESS || $Token['revoked'] !== 0
			|| $Token['expires_at'] <= time() || $Token['resource'] !== self::config()['resource']) {
			return null;
		}
		return [
			'subject' => $Token['subject'], 'scopes' => explode(' ', $Token['scope']),
			'client_id' => $Token['client_id'],
		];
	}

	/** HTTP status for a failed Result's error code. */
	public static function status(string $error): int {
		return $error === 'invalid_client' ? 401 : 400;
	}

	/** @return Config */
	private static function config(): array {
		/** @var Config $config */
		$config = config('oauth');
		return $config;
	}

	/**
	 * The application's concrete model for `oauth.models.<name>`.
	 * @template T of Model
	 * @param class-string<T> $base
	 * @return class-string<T>
	 */
	private static function model(string $name, string $base): string {
		$class = self::config()['models'][$name] ?? '';
		if (!is_subclass_of($class, $base)) {
			throw new InvalidArgumentException("oauth.models.$name must extend $base");
		}
		return $class;
	}

	private static function endpoint(string $name): string {
		return self::config()['endpoints'][$name] ?? self::config()['issuer'] . self::ENDPOINT_PATHS[$name];
	}

	/**
	 * @param array<mixed> $query
	 * @return Result<array{scope:string,code_challenge:string}>
	 */
	private static function checkAuthorization(array $query): Result {
		if (self::text($query, 'response_type') !== 'code') {
			return self::fail('unsupported_response_type', 'response_type must be code');
		}
		$challenge = self::text($query, 'code_challenge') ?? '';
		if (preg_match(self::CHALLENGE_PATTERN, $challenge) !== 1
			|| self::text($query, 'code_challenge_method') !== 'S256') {
			return self::fail('invalid_request', 'PKCE with code_challenge_method S256 is required');
		}
		$scope = self::scope(self::text($query, 'scope'));
		if ($scope === null) {
			return self::fail('invalid_scope', 'Unsupported scope');
		}
		$resource = self::config()['resource'];
		if (self::text($query, 'resource') !== $resource) {
			return self::fail('invalid_target', 'resource must be ' . $resource);
		}
		return ok(['scope' => $scope, 'code_challenge' => $challenge]);
	}

	/** Normalised space-separated scope (every scope when none was requested), null when unsupported. */
	private static function scope(?string $requested): ?string {
		$supported = self::config()['scopes'];
		if ($requested === null) {
			return implode(' ', $supported);
		}
		$list = array_values(array_unique(explode(' ', $requested)));
		return array_diff($list, $supported) === [] ? implode(' ', $list) : null;
	}

	/**
	 * @param array<mixed> $form
	 * @return Result<TokenResponse>
	 */
	private static function exchangeCode(string $client_id, array $form): Result {
		$fields = self::fields($form, ['code', 'redirect_uri', 'code_verifier']);
		if ($fields === null) {
			return self::fail('invalid_request', 'code, redirect_uri and code_verifier are required');
		}
		$Code = self::model('code', OAuthCode::class)::get(self::hash($fields['code']));
		if (!$Code->exists()) {
			return self::fail('invalid_grant', 'Authorization code is invalid');
		}
		// Redeemed before any other check: a failed attempt burns the code as well.
		if (!$Code->redeem()) {
			// Replay: the first redeemer or an attacker holds tokens from this code. Kill them (RFC 6749 4.1.2).
			self::model('token', OAuthToken::class)::revokeGrant($Code['grant_id']);
			return self::fail('invalid_grant', 'Authorization code was already used');
		}
		if ($Code['expires_at'] <= time() || $Code['client_id'] !== $client_id
			|| $Code['redirect_uri'] !== $fields['redirect_uri']) {
			return self::fail('invalid_grant', 'Authorization code is invalid or expired');
		}
		$resource = self::text($form, 'resource');
		if ($resource !== null && $resource !== $Code['resource']) {
			return self::fail('invalid_target', 'resource differs from the authorized resource');
		}
		$verifier = $fields['code_verifier'];
		$expected = self::base64url(hash('sha256', $verifier, true));
		if (preg_match(self::VERIFIER_PATTERN, $verifier) !== 1 || !hash_equals($Code['code_challenge'], $expected)) {
			return self::fail('invalid_grant', 'code_verifier does not match the code_challenge');
		}
		return ok(self::issue($Code['grant_id'], $client_id, $Code['subject'], $Code['scope'], $Code['resource']));
	}

	/**
	 * @param array<mixed> $form
	 * @return Result<TokenResponse>
	 */
	private static function rotateRefresh(string $client_id, array $form): Result {
		$refresh_token = self::text($form, 'refresh_token');
		if ($refresh_token === null) {
			return self::fail('invalid_request', 'Missing refresh_token');
		}
		$Token = self::model('token', OAuthToken::class)::get(self::hash($refresh_token));
		if (!$Token->exists() || $Token['kind'] !== OAuthToken::KIND_REFRESH || $Token['client_id'] !== $client_id) {
			return self::fail('invalid_grant', 'Refresh token is invalid');
		}
		// A rotated or revoked token reappearing means it leaked: kill the whole grant.
		if ($Token['revoked'] !== 0) {
			$Token::revokeGrant($Token['grant_id']);
			return self::fail('invalid_grant', 'Refresh token was already used');
		}
		if ($Token['expires_at'] <= time()) {
			return self::fail('invalid_grant', 'Refresh token expired');
		}
		// Validate everything before rotating, so a rejected request does not burn a good token.
		$resource = self::text($form, 'resource');
		if ($resource !== null && $resource !== $Token['resource']) {
			return self::fail('invalid_target', 'resource differs from the authorized resource');
		}
		$scope = $Token['scope'];
		$requested = self::text($form, 'scope');
		if ($requested !== null) {
			if (array_diff(explode(' ', $requested), explode(' ', $scope)) !== []) {
				return self::fail('invalid_scope', 'Scope exceeds the original grant');
			}
			$scope = $requested;
		}
		// Issued before the old one is revoked: when the grant ends meanwhile (the user disconnects the app,
		// or a concurrent rotation wins), the revoke fails here and takes the new tokens with it.
		$tokens = self::issue($Token['grant_id'], $client_id, $Token['subject'], $scope, $Token['resource']);
		if (!$Token->revoke()) {
			$Token::revokeGrant($Token['grant_id']);
			return self::fail('invalid_grant', 'Refresh token was already used');
		}
		return ok($tokens);
	}

	/** @return TokenResponse */
	private static function issue(
		string $grant_id,
		string $client_id,
		string $subject,
		string $scope,
		string $resource,
	): array {
		$ttl = self::config()['ttl'] ?? [];
		$access_ttl = $ttl['access'] ?? self::ACCESS_TTL;
		$tokens = [
			OAuthToken::KIND_ACCESS => [self::randomToken(self::SECRET_BYTES), $access_ttl],
			OAuthToken::KIND_REFRESH => [self::randomToken(self::SECRET_BYTES), $ttl['refresh'] ?? self::REFRESH_TTL],
		];
		$model = self::model('token', OAuthToken::class);
		foreach ($tokens as $kind => [$token, $token_ttl]) {
			$row = [
				'token_hash' => self::hash($token), 'kind' => $kind, 'grant_id' => $grant_id,
				'client_id' => $client_id, 'subject' => $subject, 'scope' => $scope, 'resource' => $resource,
				'expires_at' => time() + $token_ttl,
			];
			$model::create($row)->unwrap();
		}
		return [
			'access_token' => $tokens[OAuthToken::KIND_ACCESS][0], 'token_type' => 'Bearer',
			'expires_in' => $access_ttl,
			'refresh_token' => $tokens[OAuthToken::KIND_REFRESH][0], 'scope' => $scope,
		];
	}

	/** @param array<string,?string> $params null values are left out */
	private static function redirectUrl(string $redirect_uri, array $params): string {
		$params['iss'] = self::config()['issuer'];
		$query = http_build_query(
			array_filter($params, static fn(?string $value): bool => $value !== null),
			'',
			'&',
			PHP_QUERY_RFC3986,
		);
		return $redirect_uri . (str_contains($redirect_uri, '?') ? '&' : '?') . $query;
	}

	private static function isValidRedirectUri(string $uri): bool {
		if (strlen($uri) > self::MAX_REDIRECT_URI_LENGTH || preg_match(self::REDIRECT_URI_PATTERN, $uri) !== 1
			|| str_contains($uri, '#')) {
			return false;
		}
		$url = parse_url($uri);
		if ($url === false || !isset($url['scheme'], $url['host']) || isset($url['user']) || isset($url['pass'])) {
			return false;
		}
		$scheme = strtolower($url['scheme']);
		$loopback = in_array(strtolower($url['host']), self::LOOPBACK_HOSTS, true);
		if (!$loopback && preg_match(self::HOST_PATTERN, $url['host']) !== 1) {
			return false;
		}
		return $scheme === 'https' || ($scheme === 'http' && $loopback);
	}

	/**
	 * Exact match, except that a native app listens on whatever port is free: for a loopback address
	 * the port is not compared (RFC 8252 section 7.3).
	 * @param list<string> $registered
	 */
	private static function isRegisteredRedirect(string $uri, array $registered): bool {
		if (in_array($uri, $registered, true)) {
			return true;
		}
		$portless = self::withoutLoopbackPort($uri);
		return $portless !== null && self::isValidRedirectUri($uri)
			&& in_array($portless, array_map(self::withoutLoopbackPort(...), $registered), true);
	}

	/** The address without its port, null when it is not a plain http loopback one. */
	private static function withoutLoopbackPort(string $uri): ?string {
		$portless = preg_replace(self::LOOPBACK_PORT_PATTERN, '$1', $uri, 1, $count);
		return $count === 1 ? $portless : null;
	}

	/**
	 * Whether the client can work without a secret. One that prefers a key but also names 'none' can.
	 * @param array<mixed> $request
	 */
	private static function isPublic(array $request): bool {
		$also = $request['token_endpoint_auth_methods_supported'] ?? [];
		return ($request['token_endpoint_auth_method'] ?? 'none') === 'none'
			|| (is_array($also) && in_array('none', $also, true));
	}

	/**
	 * The supported values among those a client lists; it may list more than this server has (RFC 7591
	 * section 2 lets the server replace them). $allowed starts with the one the code flow cannot do without.
	 * @param non-empty-list<string> $allowed
	 * @return list<string>|null every allowed value when omitted, null when the indispensable one is missing
	 */
	private static function choice(mixed $value, array $allowed): ?array {
		if ($value === null) {
			return $allowed;
		}
		if (!is_array($value) || !in_array($allowed[0], $value, true)) {
			return null;
		}
		return array_values(array_intersect($allowed, array_filter($value, is_string(...))));
	}

	/** @param array<mixed> $input */
	private static function text(array $input, string $key): ?string {
		$value = $input[$key] ?? null;
		return is_string($value) && $value !== '' ? $value : null;
	}

	/**
	 * @param array<mixed> $input
	 * @param list<string> $keys
	 * @return array<string,string>|null null when any key is missing
	 */
	private static function fields(array $input, array $keys): ?array {
		$fields = [];
		foreach ($keys as $key) {
			$value = self::text($input, $key);
			if ($value === null) {
				return null;
			}
			$fields[$key] = $value;
		}
		return $fields;
	}

	/** @return Result<never> */
	private static function fail(string $error, string $description, ?string $redirect_url = null): Result {
		return err($error, ['description' => $description, 'redirect_url' => $redirect_url]);
	}

	private static function hash(string $secret): string {
		return hash('sha256', $secret);
	}

	/** @param int<1,max> $bytes */
	private static function randomToken(int $bytes): string {
		return self::base64url(random_bytes($bytes));
	}

	private static function base64url(string $raw): string {
		return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
	}
}
