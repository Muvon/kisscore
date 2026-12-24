<?php declare(strict_types=1);

/** @phpstan-import-type Tool from McpCatalog */
final class McpTools {
	/** A tool's text reads like the body of the action's HTTP response. */
	private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE;

	/**
	 * @param array<string,Tool> $tools
	 * @param string $name Server name a client shows and logs.
	 * @param string $instructions How to use the tools together, for the client's model; '' sends none.
	 */
	public function __construct(
		private readonly array $tools,
		private readonly string $target_host,
		private readonly string $name = 'KissCore',
		private readonly string $version = '1',
		private readonly string $instructions = '',
	) {
	}

	/** Current authenticated app identity, scoped to this request only. */
	public static function caller(): ?object {
		/** @var array{caller?:object} $identity */
		$identity = Coro::bag('mcp_identity', static fn(): array => []);
		return $identity['caller'] ?? null;
	}

	public function server(McpAccess $Access, object $Caller, string $ip): Mcp\Server {
		$Server = new Mcp\Server($this->name, $this->version, (object)['tools' => (object)[]], instructions: $this->instructions);
		foreach ($this->tools as $name => $tool) {
			if (!$Access->allows($Caller, $tool['action'])) {
				continue;
			}
			$properties = [];
			foreach ($tool['properties'] as $key => $property) {
				$properties[$key] = (object)$property;
			}
			$Definition = (object)[
				'name' => $name, 'description' => $tool['description'],
				'inputSchema' => (object)[
					'type' => 'object', 'properties' => (object)$properties,
					'required' => $tool['required'], 'additionalProperties' => false,
				],
			];
			if (isset($tool['title'])) {
				$Definition->title = $tool['title'];
			}
			if (!empty($tool['annotations'])) {
				$Definition->annotations = (object)$tool['annotations'];
			}
			$Server->tool(
				$Definition,
				fn(object $Params): object => $this->dispatch($Access, $Caller, $tool, $ip, $Params)
			);
		}
		return $Server;
	}

	/** @param Tool $tool */
	private function dispatch(McpAccess $Access, object $Caller, array $tool, string $ip, object $Params): object {
		if (!$Access->allows($Caller, $tool['action'])) {
			throw new Mcp\RpcError(-32602, 'Unknown tool: ' . str_replace('/', '_', $tool['action']));
		}
		$args = self::given($tool, (array)($Params->arguments ?? []));
		$error = self::argumentError($tool, $args);
		if ($error !== null) {
			return self::result($error, true);
		}
		$uri = $this->route($tool, $args);
		if ($uri === null) {
			return self::result('Arguments do not match the route', true);
		}
		return $this->execute($tool, $args, $Caller, $ip, $uri);
	}

	/**
	 * Some models fill an optional argument they leave out with an empty text. Where the argument lists its
	 * values that can mean nothing else, so it is dropped here.
	 *
	 * @param Tool $tool
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	private static function given(array $tool, array $args): array {
		return array_filter(
			$args,
			static fn(mixed $value, string $key): bool => $value !== '' || in_array($key, $tool['required'], true)
				|| in_array('', $tool['properties'][$key]['enum'] ?? [''], true),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * @param Tool $tool
	 * @param array<string,mixed> $args
	 */
	private static function argumentError(array $tool, array $args): ?string {
		$unknown = array_diff_key($args, $tool['properties']);
		if ($unknown !== []) {
			return 'Unknown argument: ' . implode(', ', array_keys($unknown));
		}
		$missing = array_diff($tool['required'], array_keys($args));
		if ($missing !== []) {
			return 'Missing argument: ' . implode(', ', $missing);
		}
		foreach ($args as $key => $value) {
			// Models send null for an optional argument they leave out; the importer reads it the same way.
			if ($value === null && !in_array($key, $tool['required'], true)) {
				continue;
			}
			$property = $tool['properties'][$key];
			if (isset($property['enum']) && !in_array($value, $property['enum'], true)) {
				return "Invalid argument: $key must be one of: " . implode(', ', $property['enum']);
			}
			$valid = match ($property['type']) {
				'integer' => is_int($value),
				'number' => is_float($value) || is_int($value),
				'boolean' => is_bool($value),
				'string' => is_string($value),
				default => is_array($value) || $value instanceof stdClass,
			};
			if (!$valid) {
				return "Invalid argument: $key";
			}
		}
		return null;
	}

	/**
	 * @param Tool $tool
	 * @param array<string,mixed> $args
	 */
	private function route(array $tool, array $args): ?string {
		$segments = [];
		foreach ($tool['segments'] as $segment) {
			if ($segment[0] === ':') {
				/** @var string|int $capture */
				$capture = $args[substr($segment, 1)];
				$segment = (string)$capture;
				if (!preg_match('/^[A-Za-z0-9._~-]+$/D', $segment) || $segment === '.' || $segment === '..') {
					return null;
				}
			}
			$segments[] = $segment;
		}
		$uri = $tool['pattern'] === 'home' ? '/' : '/' . implode('/', $segments);
		$route = Router::match($uri, $this->target_host);
		if ($route === null || $route['action'] !== $tool['action'] || $route['route'] !== $tool['pattern']) {
			return null;
		}
		return $uri;
	}

	/**
	 * @param Tool $tool
	 * @param array<string,mixed> $args
	 */
	private function execute(array $tool, array $args, object $Caller, string $ip, string $uri): object {
		// MCP's envelope is never parsed as action input. Match ordinary JSON HTTP input,
		// including associative arrays for nested objects and route capture precedence.
		/** @var array<string,mixed> $input */
		$input = json_decode(json_encode($args, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
		Input::setParser(static fn(): array => $input);
		Cookie::setParser(static fn(): array => []);
		Response::current(true);
		Request::current(
			fn() => Request::init(
				time: time(), time_float: microtime(true), request_uri: $uri, content_type: 'application/json',
				method: $tool['method'], host: $this->target_host, ip: $ip,
				headers: ['host' => $this->target_host, 'content-type' => 'application/json'],
			)
		);
		/** @var array{caller?:object} $identity */
		$identity = &Coro::bag('mcp_identity', static fn(): array => []);
		$identity['caller'] = $Caller;
		try {
			$value = App::executeAction();
			$failed = Response::current()->getStatus() >= 400;
			if ($value instanceof Result) {
				$value = $value->err !== null ? $value->toArray() : $value->res;
			}
			return self::result(is_string($value) ? $value : json_encode($value, self::JSON | JSON_THROW_ON_ERROR), $failed);
		} catch (ResultError $Refusal) {
			$message = $Refusal->getMessage();
			$Result = $Refusal->getResult();
			// Encode only context that unwrap() left out of its diagnostic message.
			if ($Result !== null && $Result->res && $message === $Result->err) {
				$message .= ': ' . json_encode($Result->res, self::JSON);
			}

			return self::result($message, true);
		} catch (Throwable $Exception) {
			// The client only learns that the tool failed, so this is the one trace of why.
			App::logException($Exception);
			throw $Exception;
		} finally {
			Coro::clear('mcp_identity');
		}
	}

	private static function result(string $text, bool $error): object {
		return (object)['content' => [(object)['type' => 'text', 'text' => $text]], 'isError' => $error];
	}
}
