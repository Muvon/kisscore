<?php declare(strict_types=1);

/**
 * @phpstan-type Publication array{summary:string,annotations:array<string,bool>}
 * @phpstan-type Binding array{file:string,action:string,summary:string,method:string,params:list<string>,annotations?:array<string,bool>}
 * @phpstan-type Property array{type:string|list<string>,description?:string}
 * @phpstan-type Tool array{action:string,pattern:string,segments:list<string>,method:string,description:string,properties:array<string,Property>,required:list<string>,annotations:array<string,bool>}
 */
final class McpCatalog {
	private const HINTS = [
		'readonly' => ['readOnlyHint', true],
		'destructive' => ['destructiveHint', true],
		'additive' => ['destructiveHint', false],
		'idempotent' => ['idempotentHint', true],
		'openworld' => ['openWorldHint', true],
		'closedworld' => ['openWorldHint', false],
	];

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

	/** @return Publication|null */
	public static function publication(string $content, string $file): ?array {
		$publication = null;
		foreach (token_get_all($content) as $token) {
			if (!is_array($token) || $token[0] !== T_DOC_COMMENT) {
				continue;
			}
			preg_match_all('/^\h*\*\h*@mcp\b([^\r\n]*)/m', $token[1], $tags);
			if (!$tags[1]) {
				continue;
			}
			if ($publication !== null || sizeof($tags[1]) !== 1) {
				throw new InvalidArgumentException("$file: duplicate @mcp tag");
			}
			preg_match('/^\h*\*\h+([^@*\s].*)$/m', $token[1], $match);
			$publication = [
				'summary' => trim($match[1] ?? ''),
				'annotations' => self::parseHints(trim($tags[1][0]), $file),
			];
		}
		return $publication;
	}

	/** @return array<string,bool> */
	private static function parseHints(string $hints, string $file): array {
		$annotations = [];
		if ($hints === '') {
			return $annotations;
		}
		foreach (explode(',', $hints) as $hint) {
			$hint = trim($hint);
			if (!isset(self::HINTS[$hint])) {
				throw new InvalidArgumentException("$file: Unknown @mcp hint '$hint'");
			}
			[$name, $value] = self::HINTS[$hint];
			if (isset($annotations[$name])) {
				throw new InvalidArgumentException("$file: duplicate or conflicting @mcp hint '$hint'");
			}
			$annotations[$name] = $value;
		}
		if (isset($annotations['readOnlyHint']) && (isset($annotations['destructiveHint'])
			|| isset($annotations['idempotentHint']))) {
			throw new InvalidArgumentException("$file: readonly cannot be combined with a write hint");
		}
		return $annotations;
	}

	/**
	 * @param array<string,Binding> $bindings
	 * @param array<string,array<array{name:string,type:string,description?:string}>> $imports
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
			$properties = self::argumentProperties($imports[$file] ?? [], $file);
			$tools[$name] = self::tool((string)$pattern, $binding, $properties);
		}
		ksort($tools);
		return $tools;
	}

	/**
	 * @param array<array{name:string,type:string,description?:string}> $imports
	 * @return array<string,Property>
	 */
	private static function argumentProperties(array $imports, string $file): array {
		$properties = [];
		foreach ($imports as $param) {
			$type = match ($param['type']) {
				'int', 'integer', 'uint', 'uinteger' => 'integer',
				'float', 'double', 'ufloat', 'udouble' => 'number',
				'bool', 'boolean' => 'boolean',
				'string' => 'string',
				'array' => ['array', 'object'],
				default => throw new InvalidArgumentException("$file: unsupported MCP argument type {$param['type']}"),
			};
			$property = ['type' => $type];
			if (isset($param['description'])) {
				$property['description'] = $param['description'];
			}
			$properties[$param['name']] = $property;
		}
		return $properties;
	}

	/**
	 * @param Binding $binding
	 * @param array<string,Property> $properties
	 * @return Tool
	 */
	private static function tool(string $pattern, array $binding, array $properties): array {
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
			$properties[$key] ??= ['type' => 'string'];
			if (!in_array($properties[$key]['type'], ['string', 'integer'], true)) {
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
			'properties' => $properties, 'required' => $required,
			'annotations' => $binding['annotations'] ?? [],
		];
	}
}
