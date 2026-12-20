<?php declare(strict_types=1);

final class ActionCheck {
	private int $errors = 0;
	private int $warnings = 0;
	/** @var array<string,string> */
	private array $routes = [];

	public static function run(string $project): int {
		$dir = 'app/actions';
		if (!is_dir("$project/$dir") && is_file("$project/app/core/ActionCheck.php") && is_dir("$project/skel/$dir")) {
			$dir = "skel/$dir";
		}

		$check = new self();
		$files = $check->files($project, $dir);
		foreach ($files as $file) {
			$check->checkFile($project, $file);
		}

		$count = sizeof($files);
		fwrite(STDOUT, "Actions checked: $count, errors: $check->errors, warnings: $check->warnings" . PHP_EOL);
		return $check->errors === 0 ? 0 : 1;
	}

	/** @return list<string> */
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

	private function checkFile(string $project, string $file): void {
		$content = @file_get_contents("$project/$file");
		if ($content === false) {
			$this->error("$file:1", 'Unable to read action source.');
			return;
		}

		$declared = $this->declaredParameters($content, $file);
		$bindings = [];
		foreach (Env::parseRoutes($content) as [$pattern, $names, $offset]) {
			if (in_array($names, $bindings[$pattern] ?? [], true)) {
				continue;
			}

			$bindings[$pattern][] = $names;
			$line = substr_count($content, "\n", 0, $offset) + 1;
			$this->checkRoute("$file:$line", $pattern, $names, $declared);
		}
	}

	/** @return array<string,true>|null Null when parameter annotations already have errors. */
	private function declaredParameters(string $content, string $file): ?array {
		$declared = [];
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
				$declared[$param['name']] = true;
			}
		}

		return $invalid_parameters ? null : $declared;
	}

	/**
	 * @param list<string> $names
	 * @param array<string,true>|null $declared
	 */
	private function checkRoute(string $location, string $pattern, array $names, ?array $declared): void {
		if (isset($this->routes[$pattern])) {
			$this->error($location, "Duplicate route '$pattern'; first defined at {$this->routes[$pattern]}.");
		} else {
			$this->routes[$pattern] = $location;
		}

		try {
			$captures = self::captureCount($pattern);
		} catch (RuntimeException $e) {
			$this->error($location, "Invalid route regex '$pattern': " . $e->getMessage());
			return;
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

	/** @param list<string> $names */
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

	private static function captureCount(string $pattern): int {
		$regex = Router::routeRegex($pattern);
		// Match the leading empty alternative; PCRE still exposes every numbered capture as null.
		$probe = substr_replace($regex, '|', 1, 0);
		set_error_handler(
			static function (int $severity, string $message): never {
				throw new RuntimeException($message, $severity);
			},
			E_WARNING
		);
		try {
			$matched = preg_match($probe, '', $matches, PREG_UNMATCHED_AS_NULL);
		} finally {
			restore_error_handler();
		}

		if ($matched !== 1) {
			throw new RuntimeException(preg_last_error_msg());
		}

		return sizeof(array_filter(array_keys($matches), 'is_int')) - 1;
	}

	private function error(string $location, string $message): void {
		$this->errors++;
		fwrite(STDERR, "error: $location: $message" . PHP_EOL);
	}
}
