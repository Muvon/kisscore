<?php declare(strict_types=1);

use Swoole\Http\Request as HttpRequest;
use Swoole\Http\Response as HttpResponse;

/**
 * OAuth protected resource. The application owns identity, the extension owns protocol framing.
 * @phpstan-import-type Mount from McpEndpoint
 * @phpstan-import-type Tool from McpCatalog
 */
final readonly class McpResource {
	public string $host;
	private string $resource;
	private string $issuer;
	private string $metadata_url;
	/** @var list<string> Every token needs these. */
	private array $scopes;
	/** @var list<string> What a client is told to ask for: the needed scopes, then those a person may withhold. */
	private array $offered_scopes;
	/** @var list<string> */
	private array $origins;
	private McpAccess $Access;
	private McpTools $Tools;

	/**
	 * The host of `mcp.oauth.resource` is the public host the endpoint answers on: it may sit behind a
	 * proxy and differ from the zone's own host. Requests for any other host get 404 (see serve()).
	 * @param Mount $mount
	 */
	public function __construct(array $mount, private string $path, string $target_host) {
		if (!extension_loaded('mcp') || !class_exists(Mcp\HttpServer::class)) {
			throw new RuntimeException('Enabled MCP requires ext-mcp and muvon/mcp');
		}
		$oauth = $mount['oauth'] ?? [];
		$this->resource = $oauth['resource'] ?? '';
		$this->issuer = $oauth['issuer'] ?? '';
		self::url($this->issuer, false);
		$url = self::url($this->resource, true);
		if (($url['path'] ?? '') !== $path) {
			throw new InvalidArgumentException('mcp.oauth.resource must identify the configured mount');
		}
		$this->host = strtolower($url['host']) . (isset($url['port']) ? ':' . $url['port'] : '');
		$this->metadata_url = $url['scheme'] . '://' . $this->host . '/.well-known/oauth-protected-resource' . $path;
		$this->scopes = $oauth['scopes'] ?? [];
		$this->offered_scopes = [...$this->scopes, ...$oauth['optional_scopes'] ?? []];
		foreach ($this->offered_scopes as $scope) {
			if (!preg_match('/^[\x21\x23-\x5B\x5D-\x7E]+$/D', $scope)) {
				throw new InvalidArgumentException('Invalid OAuth scope');
			}
		}
		$this->origins = $mount['origins'] ?? [];
		$class = $oauth['provider'] ?? '';
		if (!is_subclass_of($class, McpAccess::class)) {
			throw new InvalidArgumentException('mcp.oauth.provider must implement McpAccess');
		}
		$this->Access = new $class();
		/** @var array<string,Tool> $tool_map */
		$tool_map = Env::load(McpCatalog::mapFile());
		$this->Tools = new McpTools(
			$tool_map, $target_host, $mount['name'] ?? 'KissCore', (string)($mount['version'] ?? 1), $mount['instructions'] ?? ''
		);
	}

	/** @return array{scheme:string,host:string,port?:int,path?:string} */
	private static function url(string $uri, bool $allow_loopback): array {
		$url = parse_url($uri);
		if (!$url || !isset($url['host'], $url['scheme']) || !filter_var($uri, FILTER_VALIDATE_URL)
			|| array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url))) {
			throw new InvalidArgumentException('Expected canonical OAuth URL');
		}
		$local = $allow_loopback && $url['scheme'] === 'http'
		&& in_array($url['host'], ['localhost', '127.0.0.1', '[::1]'], true);
		if (!$local && $url['scheme'] !== 'https') {
			throw new InvalidArgumentException('OAuth URL requires HTTPS');
		}
		return $url;
	}

	public function serve(HttpRequest $Request, HttpResponse $Response): void {
		$local_only = str_starts_with($this->resource, 'http://');
		$remote = $Request->server['remote_addr'];
		$origin = $Request->header['origin'] ?? null;
		if (($local_only && !in_array($remote, ['127.0.0.1', '::1'], true))
			|| ($origin !== null && !in_array($origin, $this->origins, true))) {
			$Response->status(403);
			$Response->end();
			return;
		}
		if ($Request->server['request_uri'] !== $this->path) {
			$this->metadata($Request, $Response);
			return;
		}

		$identity = null;
		if (preg_match('/^Bearer ([A-Za-z0-9._~+\/-]+=*)$/iD', $Request->header['authorization'] ?? '', $match)) {
			$identity = $this->Access->authenticate($match[1], $this->issuer, $this->resource);
		}
		if ($identity === null || array_diff($this->scopes, $identity['scopes'])) {
			$challenge = 'Bearer resource_metadata="' . $this->metadata_url . '"';
			// Before the sign-in the person may choose; a token that lacks a scope is told only what is required.
			$scopes = $identity === null ? $this->offered_scopes : $this->scopes;
			if ($scopes !== []) {
				$challenge .= ', scope="' . implode(' ', $scopes) . '"';
			}
			$challenge .= match (true) {
				$identity !== null => ', error="insufficient_scope"',
				$match !== [] => ', error="invalid_token"',
				default => '',
			};
			$Response->status($identity === null ? 401 : 403);
			$Response->header('WWW-Authenticate', $challenge);
			$Response->end();
			return;
		}

		$Server = $this->Tools->server($this->Access, $identity['caller'], $remote);
		(new Mcp\HttpServer($Server, $this->origins, $this->path))($Request, $Response);
	}

	private function metadata(HttpRequest $Request, HttpResponse $Response): void {
		if ($Request->server['request_method'] !== 'GET') {
			$Response->status(405);
			$Response->header('Allow', 'GET');
			$Response->end();
			return;
		}
		$metadata = [
			'resource' => $this->resource, 'authorization_servers' => [$this->issuer],
			'scopes_supported' => $this->offered_scopes,
		];
		$Response->header('Content-Type', 'application/json');
		$Response->end(json_encode($metadata, JSON_THROW_ON_ERROR));
	}
}
