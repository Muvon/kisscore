<?php declare(strict_types=1);

/** @phpstan-type Param array{name:string,type:string,default:?string,description?:string,nullable?:true,enum?:list<string>} */
final class ParamAnnotation {
	/** @return list<Param> */
	public static function parse(string $content, string $file): array {
		// Keep the optional PHPDoc generic on its own line, even when generics are nested.
		$tag = <<<'REGEX'
~^\h*\*\h*@(?<tag>var|param)\h+
(?:(?:
	(?<optional>\??)(?<type>[a-z]+)(?:<[^\r\n]*?>)? |
	(?<values>'[^'\r\n]*'(?:\|'[^'\r\n]*')*)(?<or_null>(?:\|null)?)
)\h+)?
\$(?<name>[a-z_][a-z0-9_]*)(?<tail>[^\r\n]*)~imx
REGEX;
		preg_match_all($tag, $content, $matches, PREG_SET_ORDER);
		$params = [];
		foreach ($matches as $match) {
			// Only @var says null or lists values: a helper's own PHPDoc in the file has such @param lines too.
			if ($match['tag'] === 'param' && ($match['optional'] !== '' || $match['values'] !== '')) {
				continue;
			}
			$type = $match['values'] === '' ? $match['type'] : 'string';
			$param = self::parameter($match['name'], $type, $match['tail'], $file);
			$params[] = $param + self::shape($match, $param['default'], "$file: \${$match['name']}");
		}
		return $params;
	}

	/**
	 * What the type says beyond its name: the values it lists, and whether it takes null.
	 * @param array<string> $match
	 * @return array{enum?:list<string>,nullable?:true}
	 */
	private static function shape(array $match, ?string $default, string $location): array {
		$shape = [];
		if ($match['values'] !== '') {
			$shape['enum'] = explode("'|'", substr($match['values'], 1, -1));
			if ($default !== null && !in_array($default, $shape['enum'], true)) {
				throw new InvalidArgumentException("$location default is not one of its values");
			}
		}
		if ($match['optional'] !== '' || $match['or_null'] !== '') {
			if ($default !== null) {
				throw new InvalidArgumentException("$location is null when omitted and cannot have a default");
			}
			$shape['nullable'] = true;
		}
		return $shape;
	}

	/** @return Param */
	private static function parameter(string $name, string $type, string $tail, string $file): array {
		$description = trim($tail);
		$default = null;
		if (str_starts_with($description, '=')) {
			[$literal_type, $default, $description] = self::assignment(substr($description, 1), "$file: \$$name");
			if ($type === '') {
				$type = $literal_type;
			} elseif (!self::accepts($type, $literal_type)) {
				throw new InvalidArgumentException("$file: \$$name expects $type, got $literal_type default");
			}
		}
		if ($type === '') {
			throw new InvalidArgumentException("$file: \$$name requires a type or a literal default");
		}
		$param = compact('name', 'type', 'default');
		if ($description !== '') {
			$param['description'] = $description;
		}
		return $param;
	}

	/** @return array{string,string,string} Literal type, runtime default text, remaining description. */
	private static function assignment(string $tail, string $location): array {
		$pattern = <<<'REGEX'
~^\h*(
	"(?:\\.|[^"\\])*" | '(?:\\.|[^'\\])*' | \[\h*\] | true | false |
	[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?
)(?:\h+(.*))?$~Dx
REGEX;
		if (!preg_match($pattern, $tail, $match)) {
			throw new InvalidArgumentException("$location: expected a literal default and optional description");
		}
		$value = $match[1];
		$description = $match[2] ?? '';
		$first = $value[0];
		if ($first === '"' || $first === "'") {
			// Source text, not PHP code: only unescape the delimiter and backslash. Never interpolate variables.
			$value = strtr(substr($value, 1, -1), ['\\' . $first => $first, '\\\\' => '\\']);
			return ['string', $value, $description];
		}
		if ($first === '[') {
			return ['array', '[]', $description];
		}
		if ($value === 'true' || $value === 'false') {
			return ['bool', $value, $description];
		}
		return [strpbrk($value, '.eE') === false ? 'int' : 'float', $value, $description];
	}

	private static function accepts(string $type, string $literal_type): bool {
		return match ($type) {
			'int', 'integer', 'uint', 'uinteger' => $literal_type === 'int',
			'float', 'double', 'ufloat', 'udouble' => $literal_type === 'float' || $literal_type === 'int',
			'bool', 'boolean' => $literal_type === 'bool',
			default => $type === $literal_type,
		};
	}
}
