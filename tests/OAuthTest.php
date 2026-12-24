<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugin\Auth\OAuth;
use Plugin\Auth\OAuthClient;
use Plugin\Auth\OAuthCode;
use Plugin\Auth\OAuthToken;
use Plugin\Data\DB;
use Plugin\Data\StringIdTrait;

// What an application declares in its src (App\OAuth\OAuthClientModel.php and so on).
final class TestOAuthClientModel extends OAuthClient {
	use StringIdTrait;
}

final class TestOAuthCodeModel extends OAuthCode {
	use StringIdTrait;
}

final class TestOAuthTokenModel extends OAuthToken {
	use StringIdTrait;

	/** Runs once, just before a token is revoked: what another request does in that moment. */
	public static ?Closure $meanwhile = null;

	public function revoke(): bool {
		$meanwhile = self::$meanwhile;
		self::$meanwhile = null;
		if ($meanwhile !== null) {
			$meanwhile();
		}
		return parent::revoke();
	}
}

/**
 * Runs against a real MySQL through Plugin\Data\DB (DB_IP, DB_PORT, DB_USER, DB_PASSWORD, DB_DATABASE).
 * It creates and empties the OAuth tables, so it refuses any database whose name does not end in _test.
 */
final class OAuthTest extends TestCase {
	private const RESOURCE = 'https://app.example/mcp';
	private const ISSUER = 'https://app.example';
	private const REDIRECT = 'http://127.0.0.1:8123/callback';
	private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
	// Expiry is set from time() during the call; allow for a second boundary in between.
	private const CLOCK_SLACK = 2;
	// The columns doc/oauth.md lists, as an application would create them.
	private const SCHEMA = [
		'oauth_clients' => 'client_id VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL,
			client_name VARCHAR(100) CHARACTER SET utf8mb4 NOT NULL,
			redirect_uris TEXT CHARACTER SET latin1 NOT NULL,
			PRIMARY KEY (client_id)',
		'oauth_codes' => 'code_hash CHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL,
			grant_id VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL,
			client_id VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL,
			subject VARCHAR(128) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL,
			redirect_uri VARCHAR(2000) CHARACTER SET latin1 NOT NULL,
			scope VARCHAR(255) CHARACTER SET latin1 NOT NULL,
			resource VARCHAR(255) CHARACTER SET latin1 NOT NULL,
			code_challenge CHAR(43) CHARACTER SET latin1 NOT NULL,
			expires_at INT UNSIGNED NOT NULL,
			used TINYINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (code_hash)',
		'oauth_tokens' => 'token_hash CHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL,
			kind VARCHAR(7) CHARACTER SET latin1 NOT NULL,
			grant_id VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL,
			client_id VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL,
			subject VARCHAR(128) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL,
			scope VARCHAR(255) CHARACTER SET latin1 NOT NULL,
			resource VARCHAR(255) CHARACTER SET latin1 NOT NULL,
			expires_at INT UNSIGNED NOT NULL,
			revoked TINYINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (token_hash),
			KEY grant_id (grant_id)',
	];
	private const MODELS = [TestOAuthClientModel::class, TestOAuthCodeModel::class, TestOAuthTokenModel::class];

	private static ?string $dir = null;
	private static string|false $env_dir = false;

	public static function setUpBeforeClass(): void {
		$database = getenv('DB_DATABASE');
		if ($database === false || !str_ends_with($database, '_test')) {
			self::markTestSkipped('Needs a MySQL database named *_test in DB_DATABASE (and DB_IP, DB_PORT, DB_USER, DB_PASSWORD)');
		}
		foreach (self::SCHEMA as $table => $columns) {
			DB::query("DROP TABLE IF EXISTS $table");
			DB::query("CREATE TABLE $table ($columns)");
		}
		// Model reads its columns from the field cache bin/init builds for App models.
		self::$env_dir = getenv('ENV_DIR');
		self::$dir = sys_get_temp_dir() . '/kisscore-oauth-' . bin2hex(random_bytes(6));
		mkdir(self::$dir . '/etc/model', 0700, true);
		putenv('ENV_DIR=' . self::$dir);
		foreach (self::MODELS as $model) {
			$model::generateFieldsCache();
		}
	}

	public static function tearDownAfterClass(): void {
		if (self::$dir === null) {
			return;
		}
		array_map('unlink', glob(self::$dir . '/etc/model/*.php') ?: []);
		rmdir(self::$dir . '/etc/model');
		rmdir(self::$dir . '/etc');
		rmdir(self::$dir);
		putenv(self::$env_dir === false ? 'ENV_DIR' : 'ENV_DIR=' . self::$env_dir);
	}

	protected function setUp(): void {
		foreach (array_keys(self::SCHEMA) as $table) {
			DB::query('DELETE FROM ' . $table);
		}
	}

	private static function challenge(string $verifier = self::VERIFIER): string {
		return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
	}

	/**
	 * @param Result<mixed> $Result
	 * @return array<string,mixed>
	 */
	private function success(Result $Result): array {
		$this->assertNull($Result->err, json_encode($Result->res, JSON_THROW_ON_ERROR));
		/** @var array<string,mixed> $value */
		$value = $Result->res;
		return $value;
	}

	/** @param Result<mixed> $Result */
	private function assertFailure(string $error, Result $Result): void {
		$this->assertSame($error, $Result->err);
	}

	/** @return array<string,mixed> */
	private function register(): array {
		return $this->success(OAuth::register(['redirect_uris' => [self::REDIRECT], 'client_name' => 'Test app']));
	}

	/**
	 * @param array<string,mixed> $client
	 * @param array<string,mixed> $override
	 * @return array<string,mixed>
	 */
	private function query(array $client, array $override = []): array {
		return $override + [
			'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => self::REDIRECT,
			'code_challenge' => self::challenge(), 'code_challenge_method' => 'S256',
			'scope' => 'read', 'resource' => self::RESOURCE, 'state' => 'xyz',
		];
	}

	/** @return array<string,string> */
	private static function params(string $url): array {
		parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
		return $params;
	}

	/** @param array<string,mixed> $client */
	private function authorizedCode(array $client, string $subject = 'user-7'): string {
		/** @var array{client_id:string,client_name:string,redirect_uri:string,scope:string,state:?string,code_challenge:string,resource:string} $Request */
		$Request = $this->success(OAuth::authorize($this->query($client)));
		return self::params(OAuth::approve($Request, $subject))['code'];
	}

	/**
	 * @param array<string,mixed> $client
	 * @return array<string,mixed>
	 */
	private function codeForm(array $client, string $subject = 'user-7'): array {
		return [
			'grant_type' => 'authorization_code', 'client_id' => $client['client_id'],
			'code' => $this->authorizedCode($client, $subject), 'redirect_uri' => self::REDIRECT,
			'code_verifier' => self::VERIFIER,
		];
	}

	/**
	 * @param array<string,mixed> $client
	 * @return array<string,mixed>
	 */
	private function tokens(array $client, string $subject = 'user-7'): array {
		return $this->success(OAuth::token($this->codeForm($client, $subject)));
	}

	/**
	 * @param array<string,mixed> $client
	 * @param array<string,mixed> $tokens
	 * @return array<string,mixed>
	 */
	private function refreshForm(array $client, array $tokens): array {
		return [
			'grant_type' => 'refresh_token', 'client_id' => $client['client_id'],
			'refresh_token' => $tokens['refresh_token'],
		];
	}

	/**
	 * @param array<string,mixed> $params
	 * @return list<array<string,mixed>>
	 */
	private function rows(string $sql, array $params = []): array {
		/** @var list<array<string,mixed>> $rows */
		$rows = DB::query($sql, $params);
		return $rows;
	}

	private function verify(mixed $token): ?array {
		return OAuth::verify((string)$token);
	}

	public function testMetadata(): void {
		$metadata = OAuth::metadata();
		$this->assertSame(self::ISSUER, $metadata['issuer']);
		$this->assertSame(self::ISSUER . '/oauth/authorize', $metadata['authorization_endpoint']);
		$this->assertSame(self::ISSUER . '/oauth/token', $metadata['token_endpoint']);
		$this->assertSame(self::ISSUER . '/oauth/register', $metadata['registration_endpoint']);
		$this->assertSame(self::ISSUER . '/oauth/revoke', $metadata['revocation_endpoint']);
		$this->assertSame(['code'], $metadata['response_types_supported']);
		$this->assertSame(['authorization_code', 'refresh_token'], $metadata['grant_types_supported']);
		$this->assertSame(['S256'], $metadata['code_challenge_methods_supported']);
		$this->assertSame(['none'], $metadata['token_endpoint_auth_methods_supported']);
		$this->assertSame(['read', 'write'], $metadata['scopes_supported']);
		$this->assertTrue($metadata['authorization_response_iss_parameter_supported']);
	}

	public function testStatus(): void {
		$this->assertSame(401, OAuth::status('invalid_client'));
		$this->assertSame(400, OAuth::status('invalid_grant'));
		$this->assertSame(400, OAuth::status('invalid_request'));
	}

	public function testRegistrationAcceptsHttpsAndLoopback(): void {
		$client = $this->success(OAuth::register([
			'redirect_uris' => ['https://client.example/cb', 'http://localhost:3000/cb', 'http://[::1]:9/cb'],
			'client_name' => 'My client', 'token_endpoint_auth_method' => 'none',
			'grant_types' => ['authorization_code'], 'response_types' => ['code'],
		]));
		$this->assertEqualsWithDelta(time(), $client['client_id_issued_at'], self::CLOCK_SLACK);
		$this->assertSame('none', $client['token_endpoint_auth_method']);
		$this->assertSame(['authorization_code'], $client['grant_types']);
		$rows = $this->rows('SELECT * FROM oauth_clients WHERE client_id = :id', ['id' => $client['client_id']]);
		$this->assertSame('My client', $rows[0]['client_name'] ?? null);
		$this->assertSame($client['redirect_uris'], json_decode((string)($rows[0]['redirect_uris'] ?? ''), true));
		$this->assertNotSame($client['client_id'], $this->register()['client_id']);
	}

	public static function invalidRegistrations(): iterable {
		yield 'http non-loopback' => ['invalid_redirect_uri', ['redirect_uris' => ['http://client.example/cb']]];
		yield 'fragment' => ['invalid_redirect_uri', ['redirect_uris' => ['https://client.example/cb#x']]];
		yield 'relative' => ['invalid_redirect_uri', ['redirect_uris' => ['/cb']]];
		yield 'custom scheme' => ['invalid_redirect_uri', ['redirect_uris' => ['app://cb']]];
		yield 'credentials' => ['invalid_redirect_uri', ['redirect_uris' => ['https://u:p@client.example/cb']]];
		yield 'backslash in host' => ['invalid_redirect_uri', ['redirect_uris' => ['https://evil.example\\.client.example/cb']]];
		yield 'odd host' => ['invalid_redirect_uri', ['redirect_uris' => ['https://client_.example/cb', 'https://.example/cb', 'https://a..b/cb']]];
		yield 'missing uris' => ['invalid_redirect_uri', []];
		yield 'empty uris' => ['invalid_redirect_uri', ['redirect_uris' => []]];
		yield 'not a string' => ['invalid_redirect_uri', ['redirect_uris' => [['https://a.example']]]];
		yield 'bad auth method' => ['invalid_client_metadata', [
			'redirect_uris' => ['https://a.example/cb'], 'token_endpoint_auth_method' => 'client_secret_basic',
		]];
		yield 'bad grant type' => ['invalid_client_metadata', [
			'redirect_uris' => ['https://a.example/cb'], 'grant_types' => ['password'],
		]];
		yield 'bad response type' => ['invalid_client_metadata', [
			'redirect_uris' => ['https://a.example/cb'], 'response_types' => ['token'],
		]];
		yield 'markup in name' => ['invalid_client_metadata', [
			'redirect_uris' => ['https://a.example/cb'], 'client_name' => '<b>x</b>',
		]];
		yield 'long name' => ['invalid_client_metadata', [
			'redirect_uris' => ['https://a.example/cb'], 'client_name' => str_repeat('a', 101),
		]];
	}

	/** @param array<string,mixed> $request */
	#[DataProvider('invalidRegistrations')]
	public function testRegistrationRejects(string $error, array $request): void {
		$this->assertFailure($error, OAuth::register($request));
		$this->assertSame([], $this->rows('SELECT * FROM oauth_clients'));
	}

	public function testAuthorizeHappyPath(): void {
		$client = $this->register();
		$Request = $this->success(OAuth::authorize($this->query($client)));
		$this->assertSame('Test app', $Request['client_name']);
		$this->assertSame('read', $Request['scope']);
		$this->assertSame(self::RESOURCE, $Request['resource']);
		$this->assertSame('xyz', $Request['state']);

		/** @var array{client_id:string,client_name:string,redirect_uri:string,scope:string,state:?string,code_challenge:string,resource:string} $Request */
		$url = OAuth::approve($Request, 'user-7');
		$this->assertStringStartsWith(self::REDIRECT . '?', $url);
		$params = self::params($url);
		$this->assertSame('xyz', $params['state']);
		$this->assertSame(self::ISSUER, $params['iss']);
		$rows = $this->rows('SELECT * FROM oauth_codes');
		$this->assertCount(1, $rows);
		$this->assertSame(hash('sha256', $params['code']), $rows[0]['code_hash']);
		$this->assertEqualsWithDelta(time() + OAuth::CODE_TTL, $rows[0]['expires_at'], self::CLOCK_SLACK);
		$this->assertSame('user-7', $rows[0]['subject']);
		$this->assertSame(0, $rows[0]['used']);
	}

	public function testScopeDefaultsToAllSupported(): void {
		$client = $this->register();
		$query = $this->query($client);
		unset($query['scope']);
		$this->assertSame('read write', $this->success(OAuth::authorize($query))['scope']);
	}

	public function testDenyRedirectsWithAccessDenied(): void {
		$client = $this->register();
		/** @var array{client_id:string,client_name:string,redirect_uri:string,scope:string,state:?string,code_challenge:string,resource:string} $Request */
		$Request = $this->success(OAuth::authorize($this->query($client)));
		$params = self::params(OAuth::deny($Request));
		$this->assertSame('access_denied', $params['error']);
		$this->assertSame('xyz', $params['state']);
		$this->assertSame(self::ISSUER, $params['iss']);
		$this->assertArrayNotHasKey('code', $params);
	}

	public function testUnknownClientDoesNotRedirect(): void {
		$client = $this->register();
		$Result = OAuth::authorize($this->query($client, ['client_id' => 'nope']));
		$this->assertFailure('invalid_request', $Result);
		$this->assertNull($Result->res['redirect_url']);
	}

	public function testUnregisteredRedirectDoesNotRedirect(): void {
		$client = $this->register();
		$other = [
			self::REDIRECT . '/', 'http://localhost:8123/callback', 'http://127.0.0.1.evil.example/callback',
			'http://127.0.0.1:8124@evil.example/callback', 'https://127.0.0.1:8123/callback', 'https://evil.example/cb',
		];
		foreach ($other as $uri) {
			$Result = OAuth::authorize($this->query($client, ['redirect_uri' => $uri]));
			$this->assertFailure('invalid_request', $Result);
			$this->assertNull($Result->res['redirect_url']);
		}
	}

	public function testLoopbackRedirectMayUseAnyPort(): void {
		$uris = ['http://localhost/callback', 'http://[::1]/callback', 'https://client.example/cb'];
		$client = $this->success(OAuth::register(['redirect_uris' => $uris]));
		foreach (['http://localhost:51234/callback', 'http://localhost/callback', 'http://[::1]:9/callback'] as $uri) {
			$Request = $this->success(OAuth::authorize($this->query($client, ['redirect_uri' => $uri])));
			$this->assertSame($uri, $Request['redirect_uri'], 'the code goes to the port the app listens on');
		}
		$Result = OAuth::authorize($this->query($client, ['redirect_uri' => 'https://client.example:444/cb']));
		$this->assertFailure('invalid_request', $Result);
	}

	public function testRegistrationKeepsOnlyWhatIsSupported(): void {
		$client = $this->success(OAuth::register([
			'redirect_uris' => ['https://a.example/cb'],
			'grant_types' => ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:device_code'],
			'response_types' => ['code', 'token'],
		]));
		$this->assertSame(['authorization_code', 'refresh_token'], $client['grant_types']);
		$this->assertSame(['code'], $client['response_types']);
	}

	public function testRegistrationKeepsTheRedirectsItSupports(): void {
		// What Cursor sends.
		$kept = ['https://www.cursor.com/agents/mcp/oauth/callback', 'http://localhost:8787/callback'];
		$client = $this->success(OAuth::register(['redirect_uris' => ['cursor://anysphere.cursor-mcp/oauth/callback', ...$kept, 7]]));
		$this->assertSame($kept, $client['redirect_uris']);
		$this->success(OAuth::authorize($this->query($client, ['redirect_uri' => $kept[1]])));
		$Dropped = OAuth::authorize($this->query($client, ['redirect_uri' => 'cursor://anysphere.cursor-mcp/oauth/callback']));
		$this->assertFailure('invalid_request', $Dropped);
		$this->assertNull($Dropped->res['redirect_url']);
	}

	public function testMetadataDocumentIsStoredUnderItsUrl(): void {
		$url = 'https://client.example/oauth/client.json';
		$document = [
			'client_id' => $url, 'client_name' => 'Doc app', 'redirect_uris' => [self::REDIRECT],
			'token_endpoint_auth_method' => 'private_key_jwt',
			'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
		];
		$client = $this->success(OAuth::registerDocument($url, $document));
		$this->assertSame($url, $client['client_id']);
		$this->assertNotNull($this->verify($this->tokens($client)['access_token']));

		// The document changed: the stored client follows it, and there is still one.
		$this->success(OAuth::registerDocument($url, ['redirect_uris' => ['https://client.example/new']] + $document));
		$rows = $this->rows('SELECT * FROM oauth_clients');
		$this->assertCount(1, $rows);
		$this->assertSame(['https://client.example/new'], json_decode((string)$rows[0]['redirect_uris'], true));
		$this->assertFailure('invalid_request', OAuth::authorize($this->query($client)));
	}

	public static function invalidDocuments(): iterable {
		$url = 'https://client.example/oauth/client.json';
		$document = ['client_id' => $url, 'client_name' => 'Doc app', 'redirect_uris' => ['https://client.example/cb']];
		yield 'another client_id' => [$url, ['client_id' => 'https://evil.example/client.json'] + $document];
		yield 'no client_id' => [$url, array_diff_key($document, ['client_id' => 1])];
		yield 'no name' => [$url, ['client_name' => ''] + $document];
		yield 'no redirect_uris' => [$url, array_diff_key($document, ['redirect_uris' => 1])];
		yield 'needs a key' => [$url, ['token_endpoint_auth_method' => 'private_key_jwt'] + $document];
	}

	/** @param array<string,mixed> $document */
	#[DataProvider('invalidDocuments')]
	public function testMetadataDocumentRejects(string $url, array $document): void {
		$this->assertNotNull(OAuth::registerDocument($url, $document)->err);
		$this->assertSame([], $this->rows('SELECT * FROM oauth_clients'));
	}

	public static function badAuthorizations(): iterable {
		yield 'missing challenge' => ['invalid_request', ['code_challenge' => null]];
		yield 'missing method' => ['invalid_request', ['code_challenge_method' => null]];
		yield 'plain method' => ['invalid_request', ['code_challenge_method' => 'plain']];
		yield 'short challenge' => ['invalid_request', ['code_challenge' => 'short']];
		yield 'bad scope' => ['invalid_scope', ['scope' => 'read admin']];
		yield 'wrong resource' => ['invalid_target', ['resource' => 'https://app.example/other']];
		yield 'missing resource' => ['invalid_target', ['resource' => null]];
		yield 'token response type' => ['unsupported_response_type', ['response_type' => 'token']];
	}

	/** @param array<string,mixed> $override */
	#[DataProvider('badAuthorizations')]
	public function testAuthorizeErrorsRedirectOnceRedirectUriIsTrusted(string $error, array $override): void {
		$client = $this->register();
		$query = array_filter($this->query($client, $override), static fn(mixed $value): bool => $value !== null);
		$Result = OAuth::authorize($query);
		$this->assertFailure($error, $Result);
		$url = $Result->res['redirect_url'] ?? '';
		$this->assertStringStartsWith(self::REDIRECT . '?', $url);
		$params = self::params($url);
		$this->assertSame($error, $params['error']);
		$this->assertSame('xyz', $params['state']);
		$this->assertSame(self::ISSUER, $params['iss']);
	}

	public function testTokenExchangeIssuesBoundTokens(): void {
		$client = $this->register();
		$response = $this->tokens($client);
		$this->assertSame('Bearer', $response['token_type']);
		$this->assertSame(OAuth::ACCESS_TTL, $response['expires_in']);
		$this->assertSame('read', $response['scope']);
		$this->assertSame(
			['subject' => 'user-7', 'scopes' => ['read'], 'client_id' => $client['client_id']],
			$this->verify($response['access_token']),
		);
		$stored = $this->rows('SELECT token_hash FROM oauth_tokens');
		$this->assertCount(2, $stored);
		$this->assertNotContains($response['access_token'], array_column($stored, 'token_hash'));
		$refresh = $this->rows('SELECT * FROM oauth_tokens WHERE token_hash = :h', [
			'h' => hash('sha256', (string)$response['refresh_token']),
		]);
		$this->assertEqualsWithDelta(time() + OAuth::REFRESH_TTL, $refresh[0]['expires_at'] ?? null, self::CLOCK_SLACK);
		$this->assertSame(self::RESOURCE, $refresh[0]['resource'] ?? null);
	}

	public function testCodeReplayRevokesIssuedTokens(): void {
		$client = $this->register();
		$form = $this->codeForm($client);
		$first = $this->success(OAuth::token($form));
		$this->assertNotNull($this->verify($first['access_token']));

		$this->assertFailure('invalid_grant', OAuth::token($form));
		$this->assertNull($this->verify($first['access_token']));
		$this->assertFailure('invalid_grant', OAuth::token($this->refreshForm($client, $first)));
	}

	public function testWrongVerifierFailsAndBurnsTheCode(): void {
		$client = $this->register();
		$form = $this->codeForm($client);
		$form['code_verifier'] = self::challenge('another-verifier-of-sufficient-length-0123456789');
		$this->assertFailure('invalid_grant', OAuth::token($form));
		$form['code_verifier'] = self::VERIFIER;
		$this->assertFailure('invalid_grant', OAuth::token($form));
	}

	public function testWrongRedirectAtTokenFails(): void {
		$client = $this->register();
		$form = $this->codeForm($client);
		$form['redirect_uri'] = self::REDIRECT . '2';
		$this->assertFailure('invalid_grant', OAuth::token($form));
	}

	public function testCodeOfAnotherClientFails(): void {
		$client = $this->register();
		$other = $this->register();
		$form = $this->codeForm($client);
		$form['client_id'] = $other['client_id'];
		$this->assertFailure('invalid_grant', OAuth::token($form));
	}

	public function testExpiredCodeFails(): void {
		$client = $this->register();
		$form = $this->codeForm($client);
		DB::query('UPDATE oauth_codes SET expires_at = :now', ['now' => time()]);
		$this->assertFailure('invalid_grant', OAuth::token($form));
	}

	public function testTokenRejectsMismatchedResourceAndBadRequests(): void {
		$client = $this->register();
		$form = $this->codeForm($client) + ['resource' => 'https://app.example/other'];
		$this->assertFailure('invalid_target', OAuth::token($form));
		$this->assertFailure('unsupported_grant_type', OAuth::token([
			'grant_type' => 'password', 'client_id' => $client['client_id'],
		]));
		$Unknown = OAuth::token(['grant_type' => 'refresh_token', 'client_id' => 'nope']);
		$this->assertFailure('invalid_client', $Unknown);
		$this->assertSame(401, OAuth::status((string)$Unknown->err));
		$this->assertFailure('invalid_request', OAuth::token(['grant_type' => 'refresh_token']));
		$this->assertFailure('invalid_request', OAuth::token([
			'grant_type' => 'authorization_code', 'client_id' => $client['client_id'],
		]));
	}

	public function testRefreshRotates(): void {
		$client = $this->register();
		$first = $this->tokens($client);
		$second = $this->success(OAuth::token($this->refreshForm($client, $first)));
		$this->assertNotSame($first['refresh_token'], $second['refresh_token']);
		$this->assertNotSame($first['access_token'], $second['access_token']);
		$this->assertSame($first['scope'], $second['scope']);
		$this->assertNotNull($this->verify($second['access_token']));

		$old = $this->rows('SELECT * FROM oauth_tokens WHERE token_hash = :h', [
			'h' => hash('sha256', (string)$first['refresh_token']),
		])[0];
		$new = $this->rows('SELECT * FROM oauth_tokens WHERE token_hash = :h', [
			'h' => hash('sha256', (string)$second['refresh_token']),
		])[0];
		$this->assertSame(1, $old['revoked']);
		$this->assertSame($old['grant_id'], $new['grant_id']);
		$this->assertEqualsWithDelta(time() + OAuth::REFRESH_TTL, $new['expires_at'], self::CLOCK_SLACK);
	}

	public function testRefreshMayNarrowButNotWidenScope(): void {
		$client = $this->register();
		/** @var array{client_id:string,client_name:string,redirect_uri:string,scope:string,state:?string,code_challenge:string,resource:string} $Request */
		$Request = $this->success(OAuth::authorize($this->query($client, ['scope' => 'read write'])));
		$first = $this->success(OAuth::token([
			'grant_type' => 'authorization_code', 'client_id' => $client['client_id'],
			'code' => self::params(OAuth::approve($Request, 'user-7'))['code'],
			'redirect_uri' => self::REDIRECT, 'code_verifier' => self::VERIFIER,
		]));
		$form = $this->refreshForm($client, $first);
		$this->assertFailure('invalid_scope', OAuth::token($form + ['scope' => 'read admin']));
		$second = $this->success(OAuth::token($form + ['scope' => 'read']));
		$this->assertSame('read', $second['scope']);
	}

	public function testRefreshReuseRevokesWholeGrant(): void {
		$client = $this->register();
		$first = $this->tokens($client);
		$second = $this->success(OAuth::token($this->refreshForm($client, $first)));
		$this->assertNotNull($this->verify($second['access_token']));

		$this->assertFailure('invalid_grant', OAuth::token($this->refreshForm($client, $first)));
		$this->assertNull($this->verify($second['access_token']));
		$this->assertFailure('invalid_grant', OAuth::token($this->refreshForm($client, $second)));
	}

	public function testGrantEndedDuringRotationLeavesNoToken(): void {
		$client = $this->register();
		$first = $this->tokens($client);
		$grant_id = TestOAuthTokenModel::get(hash('sha256', (string)$first['refresh_token']))['grant_id'];
		TestOAuthTokenModel::$meanwhile = static fn() => TestOAuthTokenModel::revokeGrant($grant_id);
		$this->assertFailure('invalid_grant', OAuth::token($this->refreshForm($client, $first)));
		$this->assertSame([], $this->rows('SELECT * FROM oauth_tokens WHERE revoked = 0'));
	}

	public function testRefreshByAnotherClientFailsWithoutRevoking(): void {
		$client = $this->register();
		$other = $this->register();
		$first = $this->tokens($client);
		$this->assertFailure('invalid_grant', OAuth::token($this->refreshForm($other, $first)));
		$this->assertNotNull($this->verify($first['access_token']));
	}

	public function testExpiredRefreshFails(): void {
		$client = $this->register();
		$first = $this->tokens($client);
		DB::query('UPDATE oauth_tokens SET expires_at = :now WHERE kind = :kind', ['now' => time(), 'kind' => 'refresh']);
		$this->assertFailure('invalid_grant', OAuth::token($this->refreshForm($client, $first)));
	}

	public function testRevokeAccessTokenLeavesRefreshUsable(): void {
		$client = $this->register();
		$response = $this->tokens($client);
		OAuth::revoke((string)$response['access_token']);
		$this->assertNull($this->verify($response['access_token']));
		$second = $this->success(OAuth::token($this->refreshForm($client, $response)));
		$this->assertNotNull($this->verify($second['access_token']));
	}

	public function testRevokeRefreshTokenRevokesGrantAndUnknownIsSilent(): void {
		$client = $this->register();
		$response = $this->tokens($client);
		OAuth::revoke('unknown-token');
		OAuth::revoke((string)$response['refresh_token']);
		$this->assertNull($this->verify($response['access_token']));
		$this->assertFailure('invalid_grant', OAuth::token($this->refreshForm($client, $response)));
		OAuth::revoke((string)$response['refresh_token']);
	}

	public function testExpiredAccessTokenFailsVerify(): void {
		$client = $this->register();
		$response = $this->tokens($client);
		$expire = fn(int $at): mixed => DB::query('UPDATE oauth_tokens SET expires_at = :at WHERE kind = :kind', [
			'at' => $at, 'kind' => 'access',
		]);
		$expire(time() + 1);
		$this->assertNotNull($this->verify($response['access_token']));
		$expire(time());
		$this->assertNull($this->verify($response['access_token']));
	}

	public function testVerifyRejectsOtherResourceRefreshAndUnknownTokens(): void {
		$client = $this->register();
		$response = $this->tokens($client);
		$this->assertNull($this->verify($response['refresh_token']));
		$this->assertNull($this->verify('unknown-token'));
		DB::query('UPDATE oauth_tokens SET resource = :resource', ['resource' => 'https://app.example/other']);
		$this->assertNull($this->verify($response['access_token']));
	}

	public function testConcurrentRedeemAndRevokeHaveOneWinner(): void {
		$client = $this->register();
		$code_hash = hash('sha256', $this->authorizedCode($client));
		$First = TestOAuthCodeModel::get($code_hash);
		$Second = TestOAuthCodeModel::get($code_hash);
		$this->assertTrue($First->redeem());
		$this->assertFalse($Second->redeem());

		$response = $this->tokens($client);
		$token_hash = hash('sha256', (string)$response['refresh_token']);
		$First = TestOAuthTokenModel::get($token_hash);
		$Second = TestOAuthTokenModel::get($token_hash);
		$this->assertTrue($First->revoke());
		$this->assertFalse($Second->revoke());
	}
}
