<?php declare(strict_types=1);

/**
 * @phpstan-type Publication array{summary:string,annotations:array<string,bool>}
 * @phpstan-type Binding array{file:string,action:string,summary:string,method:string,params:list<string>,annotations?:array<string,bool>}
 * @phpstan-type Property array{type:string|list<string>,description?:string,default?:int|float|bool|string|array{}}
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

	/**
	 * Read the source opt-in and its hints for actions in the configured publication zone.
	 *
	 * @param string $content PHP source to tokenize without executing.
	 * @param string $file Source path used in publication diagnostics.
	 * @return Publication|null Publication metadata, or null when no tag exists.
	 */
	public static function publication(string $content, string $file): ?array {
		$publication = null;
		foreach (self::publicationTags($content) as [$doc, $tags]) {
			if ($publication !== null || sizeof($tags) !== 1) {
				throw new InvalidArgumentException("$file: duplicate @mcp tag");
			}
			$publication = [
				'summary' => self::summary($doc),
				'annotations' => self::parseHints(trim($tags[0]), $file),
			];
		}
		return $publication;
	}

	/**
	 * Locate publication tags in PHP doc comments, not in executable code or strings.
	 *
	 * @param string $content PHP source to tokenize without loading the action.
	 * @return Generator<int,array{string,list<string>}> Each tagged doc comment and its raw tag tails.
	 * @internal
	 */
	public static function publicationTags(string $content): Generator {
		foreach (token_get_all($content) as $token) {
			if (!is_array($token) || $token[0] !== T_DOC_COMMENT) {
				continue;
			}
			preg_match_all('/^\h*\*\h*@mcp\b([^\r\n]*)/m', $token[1], $tags);
			if ($tags[1] === []) {
				continue;
			}
			yield [$token[1], $tags[1]];
		}
	}

	/**
	 * The docblock prose before its first tag, so a model reads all of it, not only the first line.
	 * Lines of one paragraph join with a space; a blank line starts a new paragraph.
	 */
	private static function summary(string $doc): string {
		$body = preg_replace(['~^/\*\*~', '~\*/$~'], '', $doc) ?? '';
		$paragraphs = [''];
		foreach (preg_split('/\R/', $body) ?: [] as $line) {
			$text = trim(preg_replace('~^\h*\*?~', '', $line) ?? '');
			if (str_starts_with($text, '@')) {
				break;
			}
			$last = array_key_last($paragraphs);
			if ($text !== '') {
				$paragraphs[$last] = ltrim($paragraphs[$last] . ' ' . $text);
			} elseif ($paragraphs[$last] !== '') {
				$paragraphs[] = '';
			}
		}
		return implode("\n", array_filter($paragraphs, static fn(string $p): bool => $p !== ''));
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
	 * @param array<string,array<array{name:string,type:string,default?:?string,description?:string}>> $imports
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
	 * @param array<array{name:string,type:string,default?:?string,description?:string}> $imports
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
			// No default means the action expects the caller to send it; a default makes it optional.
			$default = $param['default'] ?? null;
			if ($default !== null) {
				$property['default'] = match ($type) {
					'integer' => (int)$default,
					'number' => (float)$default,
					'boolean' => $default === 'true',
					'string' => $default,
					default => [],
				};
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
		$without_default = static fn(array $property): bool => !array_key_exists('default', $property);
		$required = [...$required, ...array_keys(array_filter($properties, $without_default))];
		$required = array_values(array_unique($required));
		return [
			'action' => $binding['action'], 'pattern' => $pattern, 'method' => $binding['method'] ?: 'GET',
			'description' => $binding['summary'], 'segments' => $segments,
			'properties' => $properties, 'required' => $required,
			'annotations' => $binding['annotations'] ?? [],
		];
	}
}
