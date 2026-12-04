<?php declare(strict_types=1);

/**
 * @phpstan-type Binding array{file:string,action:string,summary:string,method:string,params:list<string>}
 * @phpstan-type Tool array{action:string,pattern:string,segments:list<string>,method:string,description:string,types:array<string,string|list<string>>,required:list<string>}
 */
final class McpCatalog {
	public static function mapFile(): string {
		return getenv('CONFIG_DIR') . '/mcp_tool_map.php';
	}

	public static function zone(): string {
		/** @var list<string> $zones */
		$zones = config('common.zones');
		$zone = config('mcp.zone', $zones[0]);
		if (!is_string($zone) || !in_array($zone, $zones, true)) {
			throw new InvalidArgumentException('mcp.zone must be a configured zone');
		}
		return $zone;
	}

	/** Only a bare marker in an actual PHPDoc opts in; a string literal must never publish an action. */
	public static function summary(string $content): ?string {
		foreach (token_get_all($content) as $token) {
			if (is_array($token) && $token[0] === T_DOC_COMMENT && preg_match('/^\h*\*\h*@mcp\h*$/m', $token[1])) {
				preg_match('/^\h*\*\h+([^@*\s].*)$/m', $token[1], $match);
				return trim($match[1] ?? '');
			}
		}
		return null;
	}

	/**
	 * @param array<string,Binding> $bindings
	 * @param array<string,array<array{name:string,type:string}>> $imports
	 * @return array<string,Tool>
	 */
	public static function compile(array $bindings, array $imports): array {
		$tools = [];
		foreach ($bindings as $pattern => $binding) {
			$file = $binding['file'];
			$name = str_replace('/', '_', $binding['action']);
			if (isset($tools[$name]) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $name)) {
				throw new InvalidArgumentException("$file: duplicate or invalid MCP tool name: $name");
			}
			if (str_contains($binding['method'], ',')) {
				throw new InvalidArgumentException("$file: ambiguous MCP method");
			}
			$types = self::argumentTypes($imports[$file] ?? [], $file);
			$tools[$name] = self::tool((string)$pattern, $binding, $types);
		}
		ksort($tools);
		return $tools;
	}

	/**
	 * @param array<array{name:string,type:string}> $imports
	 * @return array<string,string|list<string>>
	 */
	private static function argumentTypes(array $imports, string $file): array {
		$types = [];
		foreach ($imports as $param) {
			$types[$param['name']] = match ($param['type']) {
				'int', 'integer', 'uint', 'uinteger' => 'integer',
				'float', 'double', 'ufloat', 'udouble' => 'number',
				'bool', 'boolean' => 'boolean',
				'string' => 'string',
				'array' => ['array', 'object'],
				default => throw new InvalidArgumentException("$file: unsupported MCP argument type {$param['type']}"),
			};
		}
		return $types;
	}

	/**
	 * @param Binding $binding
	 * @param array<string,string|list<string>> $types
	 * @return Tool
	 */
	private static function tool(string $pattern, array $binding, array $types): array {
		$file = $binding['file'];

		$segments = [];
		$required = [];
		$offset = 0;
		// Tokenize whole segments, not explode('/'): ([^/]+) is one capture.
		$token = '~\G(?:([a-zA-Z0-9_-]+)|\((?:\\\\[dw]|\[\^/\]|\[[a-zA-Z0-9_-]+\])\+\))(?:/|$)~D';
		if ($pattern === '' || str_ends_with($pattern, '/')) {
			throw new InvalidArgumentException("$file: empty MCP route segment");
		}
		while ($offset < strlen($pattern)) {
			if (!preg_match($token, $pattern, $m, 0, $offset)) {
				throw new InvalidArgumentException("$file: unsupported MCP route $pattern");
			}
			$offset += strlen($m[0]);
			if (($m[1] ?? '') !== '') {
				$segments[] = $m[1];
				continue;
			}
			$key = $binding['params'][sizeof($required)] ?? '';
			if (!preg_match('/^[a-zA-Z_][a-zA-Z_0-9]*$/D', $key) || in_array($key, $required, true)) {
				throw new InvalidArgumentException("$file: expected one named parameter per capture");
			}
			$required[] = $key;
			$types[$key] ??= 'string';
			if (!in_array($types[$key], ['string', 'integer'], true)) {
				throw new InvalidArgumentException("$file: unsupported path parameter $key");
			}
			$segments[] = ':' . $key;
		}
		if ($required !== $binding['params']) {
			throw new InvalidArgumentException("$file: capture count mismatch");
		}
		return [
			'action' => $binding['action'], 'pattern' => $pattern, 'method' => $binding['method'] ?: 'GET',
			'description' => $binding['summary'], 'segments' => $segments,
			'types' => $types, 'required' => $required,
		];
	}
}
