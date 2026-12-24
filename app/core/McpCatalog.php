<?php declare(strict_types=1);

/**
 * @phpstan-type Publication array{summary:string,annotations:array<string,bool>,title?:string}
 * @phpstan-type Binding array{file:string,action:string,summary:string,method:string,params:list<string>,annotations?:array<string,bool>,title?:string}
 * @phpstan-import-type Param from ParamAnnotation
 * @phpstan-type Property array{type:string|list<string>,enum?:list<string>,description?:string,default?:int|float|bool|string|array{}}
 * @phpstan-type Tool array{action:string,pattern:string,segments:list<string>,method:string,description:string,properties:array<string,Property>,required:list<string>,annotations:array<string,bool>,title?:string}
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
			] + self::title($doc, $file);
		}
		return $publication;
	}

	/** @return array{title?:string} The tool's name as a person reads it, from `@title` in the same docblock. */
	private static function title(string $doc, string $file): array {
		preg_match_all('/^\h*\*\h*@title\b([^\r\n]*)/m', $doc, $tags);
		if ($tags[1] === []) {
			return [];
		}
		$title = trim($tags[1][0]);
		if ($title === '' || sizeof($tags[1]) !== 1) {
			throw new InvalidArgumentException("$file: expected one @title with a text");
		}
		return ['title' => $title];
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
		if (isset($annotations['readOnlyHint'])) {
			// Left out, a client takes it as true, and some read this hint alone.
			$annotations['destructiveHint'] = false;
		}
		return $annotations;
	}

	/**
	 * @param array<string,Binding> $bindings
	 * @param array<string,list<Param>> $imports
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
			// Of two declarations of one name the last counts, as in the importer.
			$params = array_column($imports[$file] ?? [], null, 'name');
			// An argument may be left out when it has a default, or a type that takes null.
			$needed = array_filter(
				$params,
				static fn(array $param): bool => ($param['default'] ?? null) === null && !isset($param['nullable'])
			);
			$properties = self::argumentProperties($params, $file);
			$tools[$name] = self::tool((string)$pattern, $binding, $properties, array_column($needed, 'name'));
		}
		ksort($tools);
		return $tools;
	}

	/**
	 * @param array<Param> $imports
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
			if (isset($param['enum'])) {
				$property['enum'] = $param['enum'];
			}
			if (isset($param['description'])) {
				$property['description'] = $param['description'];
			}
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
	 * @param list<string> $needed Arguments the action cannot do without.
	 * @return Tool
	 */
	private static function tool(string $pattern, array $binding, array $properties, array $needed): array {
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
		$required = array_values(array_unique([...$required, ...$needed]));
		return [
			'action' => $binding['action'], 'pattern' => $pattern, 'method' => $binding['method'] ?: 'GET',
			'description' => $binding['summary'], 'segments' => $segments,
			'properties' => $properties, 'required' => $required,
			'annotations' => $binding['annotations'] ?? [],
		] + (isset($binding['title']) ? ['title' => $binding['title']] : []);
	}
}
