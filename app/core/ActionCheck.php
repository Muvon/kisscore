<?php declare(strict_types=1);

/** @phpstan-import-type Param from ParamAnnotation */
final class ActionCheck {
	private int $errors = 0;
	private int $warnings = 0;
	/** @var array<string,string> */
	private array $routes = [];

	/**
	 * Validate action annotations without bootstrapping the application.
	 *
	 * @param string $project Project root used to locate action source files.
	 * @return int CLI exit status: 1 on errors, 0 otherwise (including warnings).
	 */
	public static function run(string $project): int {
		$check = new self();
		$count = $check->inspect($project);
		fwrite(STDOUT, "Actions checked: $count, errors: $check->errors, warnings: $check->warnings" . PHP_EOL);
		return $check->errors === 0 ? 0 : 1;
	}

	/**
	 * List route declarations and their effective bindings while reporting validation errors separately.
	 *
	 * @param string $project Project root whose action sources supply the inventory.
	 * @return int CLI exit status: 1 on errors, 0 otherwise.
	 */
	public static function listRoutes(string $project): int {
		$check = new self();
		$check->inspect($project, STDOUT);
		return $check->errors === 0 ? 0 : 1;
	}

	/**
	 * Scan the project’s application actions or, in the framework checkout, its skeleton actions.
	 *
	 * @param string $project Project root used to discover and read source files.
	 * @param resource|null $inventory Stream for each inventory entry; omit for validation only.
	 * @return int Number of action files inspected.
	 */
	private function inspect(string $project, mixed $inventory = null): int {
		$dir = 'app/actions';
		if (!is_dir("$project/$dir") && is_file("$project/app/core/ActionCheck.php") && is_dir("$project/skel/$dir")) {
			$dir = "skel/$dir";
		}

		$files = $this->files($project, $dir);
		foreach ($files as $file) {
			$this->checkFile($project, $file, $inventory);
		}
		return sizeof($files);
	}

	/**
	 * Discover actions in stable order so the first declaration in duplicate diagnostics is predictable.
	 *
	 * @param string $project Project root to strip from diagnostic paths.
	 * @param string $dir Project-relative action directory to scan.
	 * @return list<string> Sorted project-relative PHP paths; empty on discovery failure.
	 */
	private function files(string $project, string $dir): array {
		$path = "$project/$dir";
		if (!is_dir($path)) {
			$this->error("$dir:1", 'Actions directory not found.');
			return [];
		}

		try {
			$files = Env::getPHPFiles($path);
		} catch (UnexpectedValueException $e) {
			$this->error("$dir:1", $e->getMessage());
			return [];
		}

		sort($files, SORT_STRING);
		return array_map(static fn (string $file): string => substr($file, strlen($project) + 1), $files);
	}

	/**
	 * Check route declarations and their imports in one action without executing it.
	 *
	 * @param string $project Project root used to open the action source.
	 * @param string $file Project-relative source path used in diagnostics and inventory entries.
	 * @param resource|null $inventory Stream for inventory entries, including duplicates; null only validates.
	 */
	private function checkFile(string $project, string $file, mixed $inventory): void {
		$content = @file_get_contents("$project/$file");
		if ($content === false) {
			$this->error("$file:1", 'Unable to read action source.');
			return;
		}

		[$parameters, $valid_parameters] = $this->parameters($content, $file);
		$declared = $valid_parameters ? array_fill_keys(array_column($parameters, 'name'), true) : null;
		$listing = null;
		if ($inventory !== null) {
			$imports = '';
			foreach ($parameters as $param) {
				$value = $param['default'];
				$default = match (true) {
					$value === null => '',
					$param['type'] === 'string' => ' = ' . var_export($value, true),
					default => ' = ' . $value,
				};
				$imports .= '  import: ' . self::typeName($param) . " \${$param['name']}$default" . PHP_EOL;
			}
			$listing = [
				$inventory,
				Env::parseMethodAnnotation($content) ?: 'ANY',
				Env::parseZoneAnnotation($content) ?? '<default>',
				$imports,
			];
		}
		$has_mcp_tag = str_contains($content, '@mcp') && McpCatalog::publicationTags($content)->valid();
		$bindings = [];
		foreach (Env::parseRoutes($content) as [$pattern, $names, $offset]) {
			$line = substr_count($content, "\n", 0, $offset) + 1;
			$location = "$file:$line";
			[$captures, $names, $has_named_capture] = self::inspectRoute($location, $pattern, $names, $listing);

			if (in_array($names, $bindings[$pattern] ?? [], true)) {
				continue;
			}
			$bindings[$pattern][] = $names;
			$this->checkRoute($location, $pattern, $captures, $names, $declared, $has_mcp_tag && $has_named_capture);
		}
	}

	/**
	 * Resolve effective bindings and list every declaration, even those with invalid regexes.
	 *
	 * @param string $location Source path and line of this declaration.
	 * @param string $pattern Route expression whose captures determine the bindings.
	 * @param list<string> $names Explicit binding names; an empty list permits inference.
	 * @param array{resource,string,string,string}|null $listing Output stream, methods, zone and imports.
	 * @return array{int|string,list<string>,bool} Capture count or error, effective names, and named-capture presence.
	 */
	private static function inspectRoute(string $location, string $pattern, array $names, ?array $listing): array {
		try {
			[$captures, $inferred, $has_named_capture] = Router::routeCaptures($pattern);
			$names = $names ?: $inferred;
		} catch (RuntimeException $e) {
			$captures = $e->getMessage();
			$has_named_capture = false;
		}

		if ($listing !== null) {
			[$stream, $method, $zone, $imports] = $listing;
			$count = is_int($captures) ? $captures : 'invalid';
			$binding_list = $names === [] ? '(none)' : implode(', ', $names);
			fwrite(
				$stream,
				"$location  $method  zone=$zone  $pattern" . PHP_EOL
				. "  captures: $count; bindings: $binding_list" . PHP_EOL . $imports
			);
		}
		return [$captures, $names, $has_named_capture];
	}

	/**
	 * Write an import's type the way its action declares it.
	 *
	 * @param Param $param Parsed import.
	 */
	private static function typeName(array $param): string {
		$nullable = isset($param['nullable']);
		return isset($param['enum'])
			? "'" . implode("'|'", $param['enum']) . "'" . ($nullable ? '|null' : '')
			: ($nullable ? '?' : '') . $param['type'];
	}

	/**
	 * Scan annotations line by line to report bad imports and bare route colons at their source.
	 *
	 * @param string $content Action source whose annotations are parsed without executing PHP.
	 * @param string $file Project-relative path used to locate annotation errors.
	 * @return array{list<Param>,bool} Parsed imports and whether all imports parsed successfully.
	 */
	private function parameters(string $content, string $file): array {
		$parameters = [];
		$invalid_parameters = false;
		// Parameter annotations are single-line; parse separately to report every invalid default at its source.
		foreach (explode("\n", $content) as $index => $source) {
			if (!str_contains($source, '@')) {
				continue;
			}

			$location = $file . ':' . ($index + 1);
			// The shared parser ignores a bare colon; whitespace-only lists are checked as parsed routes.
			if (preg_match('/^\h*\*\h*@route\h+[^:\r\n]+:\z/iu', $source) === 1) {
				$this->error($location, 'Malformed @route: supply capture names after the colon or remove it.');
				continue;
			}

			try {
				$params = ParamAnnotation::parse($source, $location);
			} catch (InvalidArgumentException $e) {
				$invalid_parameters = true;
				$this->errors++;
				fwrite(STDERR, 'error: ' . $e->getMessage() . PHP_EOL);
				continue;
			}

			foreach ($params as $param) {
				$parameters[] = $param;
			}
		}

		return [$parameters, !$invalid_parameters];
	}

	/**
	 * Validate each unique route binding, then check its imports and MCP compatibility.
	 *
	 * @param string $location Source path and line where diagnostics should point.
	 * @param string $pattern Route expression included in diagnostics.
	 * @param int|string $captures Number of PCRE groups the names must cover or the regex error.
	 * @param list<string> $names Effective binding names, which may still contain empty or repeated entries.
	 * @param array<string,true>|null $declared Action imports by name; null suppresses follow-up import warnings.
	 * @param bool $named_mcp_route Whether the action opts in and the route has any PCRE-named capture.
	 */
	private function checkRoute(
		string $location,
		string $pattern,
		int|string $captures,
		array $names,
		?array $declared,
		bool $named_mcp_route,
	): void {
		if (isset($this->routes[$pattern])) {
			$this->error($location, "Duplicate route '$pattern'; first defined at {$this->routes[$pattern]}.");
		}
		$this->routes[$pattern] ??= $location;

		if (is_string($captures)) {
			$this->error($location, "Invalid route regex '$pattern': " . $captures);
			return;
		}

		if ($named_mcp_route) {
			$this->warnings++;
			fwrite(
				STDERR,
				"warning: $location: PCRE-named captures are HTTP-only and incompatible with MCP." . PHP_EOL
			);
		}

		if ($captures !== sizeof($names) || in_array('', $names, true)) {
			$this->error($location, self::nameMismatch($pattern, $captures, $names));
			return;
		}

		$name_counts = array_count_values($names);
		foreach ($name_counts as $name => $count) {
			if ($count < 2) {
				continue;
			}

			$this->error($location, "Route '$pattern' repeats capture name '$name'; use distinct names.");
		}

		if ($declared === null || sizeof($name_counts) !== sizeof($names)) {
			return;
		}

		foreach ($names as $name) {
			if (isset($declared[$name])) {
				continue;
			}

			$this->warnings++;
			fwrite(
				STDERR,
				"warning: $location: Route '$pattern' capture '$name' is not imported;"
				. ' add @var or @param, or read it explicitly with Input::get().' . PHP_EOL
			);
		}
	}

	/**
	 * Explain how to correct a binding list that does not match the route captures.
	 *
	 * @param string $pattern Route expression to identify in the diagnostic.
	 * @param int $captures Number of PCRE groups that need names.
	 * @param list<string> $names Binding list to check for excess or missing names.
	 */
	private static function nameMismatch(string $pattern, int $captures, array $names): string {
		$has_name = static fn (string $name): bool => $name !== '';
		$count = sizeof(array_filter($names, $has_name));
		$message = "Route '$pattern' (captures: $captures, names: $count):";
		$excess_names = array_filter(array_slice($names, $captures), $has_name);
		$excess = implode(', ', $excess_names);
		if ($excess !== '') {
			return "$message remove excess names: $excess.";
		}

		return $captures === 0 ? "$message remove the empty name list." : "$message supply one name per capture.";
	}

	/**
	 * Record a validation error for the CLI exit status and write its diagnostic to STDERR.
	 *
	 * @param string $location Source path and line that identify where to make the correction.
	 * @param string $message Problem or correction to display after the location.
	 */
	private function error(string $location, string $message): void {
		$this->errors++;
		fwrite(STDERR, "error: $location: $message" . PHP_EOL);
	}
}
