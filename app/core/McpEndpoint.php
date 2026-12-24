<?php declare(strict_types=1);

use Swoole\Http\Request as HttpRequest;
use Swoole\Http\Response as HttpResponse;

/**
 * @phpstan-type Mount array{enabled?:bool,name?:string,version?:string|int|float,instructions?:string,path?:string,port?:int,bind?:string,origins?:list<string>,oauth?:array{resource?:string,issuer?:string,provider?:string,scopes?:list<string>,optional_scopes?:list<string>}}
 */
final readonly class McpEndpoint {
	private string $path;
	private string $metadata_path;
	private ?McpResource $Resource;
	private ?int $port;
	private string $bind;
	/** @var list<string> */
	private array $other_hosts;

	public static function configured(): ?self {
		/** @var Mount|null $mount */
		$mount = config('mcp', null);
		return $mount === null ? null : new self($mount);
	}

	/** @param Mount $mount */
	private function __construct(array $mount) {
		$this->path = $mount['path'] ?? '/mcp';
		if (!preg_match('~^/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+$~D', $this->path)) {
			throw new InvalidArgumentException('Invalid mcp.path');
		}
		$this->metadata_path = '/.well-known/oauth-protected-resource' . $this->path;
		$this->port = $mount['port'] ?? null;
		$this->bind = $mount['bind'] ?? '127.0.0.1';
		/** @var int|string $api_port */
		$api_port = config('server.port');
		if (($this->port === null && isset($mount['bind']))
			|| ($this->port !== null && ($this->port < 1 || $this->port > 65535))
			|| $this->port === (int)$api_port || !filter_var($this->bind, FILTER_VALIDATE_IP)) {
			throw new InvalidArgumentException('Invalid MCP listener: bind requires a distinct port');
		}
		/** @var string $domain */
		$domain = config('common.domain');
		$zone = McpCatalog::zone();
		$target_host = "$zone.$domain";
		$this->other_hosts = self::otherHosts($domain, $zone);
		$this->Resource = ($mount['enabled'] ?? false) === true
		? new McpResource($mount, $this->path, $target_host)
		: null;
	}

	/** @return list<string> */
	private static function otherHosts(string $domain, string $zone): array {
		/** @var list<string> $zones */
		$zones = config('common.zones');
		$hosts = [];
		foreach (array_diff($zones, [$zone]) as $other) {
			$hosts[] = "$other.$domain";
			if ($other !== 'www') {
				continue;
			}
			$hosts[] = $domain;
		}
		return $hosts;
	}

	public function listen(Swoole\Http\Server $Server): void {
		if ($this->port === null || $this->Resource === null) {
			return;
		}
		$type = str_contains($this->bind, ':') ? SWOOLE_SOCK_TCP6 : SWOOLE_SOCK_TCP;
		if (!$Server->listen($this->bind, $this->port, $type)) {
			throw new RuntimeException('Cannot open MCP listener');
		}
	}

	/** Called after route compilation; a reserved path must not shadow an action or static file. */
	public static function validateRoutes(): void {
		if (config('mcp', null) === null) {
			return;
		}
		/** @var string $path */
		$path = config('mcp.path', '/mcp');
		/** @var string $domain */
		$domain = config('common.domain');
		$hosts = [McpCatalog::zone() . '.' . $domain];
		// The public host may belong to another zone; a route it explicitly declares would shadow the mount.
		/** @var string $resource */
		$resource = config('mcp.oauth.resource', '');
		$public = parse_url($resource, PHP_URL_HOST);
		if (is_string($public) && in_array(strtolower($public), self::otherHosts($domain, McpCatalog::zone()), true)) {
			$hosts[] = strtolower($public);
		}
		foreach ($hosts as $host) {
			foreach ([$path, '/.well-known/oauth-protected-resource' . $path] as $reserved) {
				if (file_exists(getenv('STATIC_DIR') . $reserved)
					|| (config('mcp.port', null) === null && Router::match($reserved, $host) !== null)) {
					throw new InvalidArgumentException("Reserved MCP path collision: $reserved");
				}
			}
		}
	}

	/** True means the response belongs entirely to MCP, never to App's HTTP encoder. */
	public function handle(HttpRequest $Request, HttpResponse $Response): bool {
		$dedicated = $this->port !== null && $Request->server['server_port'] === $this->port;
		$path = $Request->server['request_uri'];
		$reserved = $path === $this->path || $path === $this->metadata_path;
		if (!$reserved && !$dedicated) {
			return false;
		}
		// Preserve a different API zone's explicit route, but never use Router's unknown-host fallback.
		$host = strtolower($Request->header['host'] ?? '');
		if (!$dedicated && in_array($host, $this->other_hosts, true) && Router::match($path, $host) !== null) {
			return false;
		}
		if (!$reserved || $this->Resource === null || ($this->port !== null && !$dedicated)
			|| $host !== $this->Resource->host) {
			$Response->status(404);
			$Response->end();
			return true;
		}
		try {
			$this->Resource->serve($Request, $Response);
		} catch (Throwable $Exception) {
			// Verifier exceptions can contain raw credentials. Do not log their arguments or message.
			App::log('MCP resource request failed', ['exception' => $Exception::class]);
			$Response->status(500);
			$Response->end();
		}
		return true;
	}
}
