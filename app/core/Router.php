<?php declare(strict_types=1);

/**
 * Swoole Router for kisscore
 */
final class Router
{
	/** @var array<array<string,mixed>>|null */
	private static ?array $routes = null;
	/** @var array<array<string,mixed>>|null */
	private static ?array $compiled = null;

	/**
	 * Generate route map from action files
	 * @return array<array<string,mixed>>
	 */
	public static function generateMap(): array {
		/** @var string $uriMapFile */
		$uriMapFile = config('common.uri_map_file');
		$routes = Env::load($uriMapFile);
		uasort(
			$routes, function (mixed $a, mixed $b): int {
				/** @var array<mixed> $aArr */
				$aArr = $a;
				/** @var array<mixed> $bArr */
				$bArr = $b;
				// Inferred-route ranking metadata is not a binding.
				$a_size = sizeof($aArr) - (int)isset($aArr['specificity_length']);
				$b_size = sizeof($bArr) - (int)isset($bArr['specificity_length']);
				return ($a_size > $b_size) ? 1 : -1;
			}
		);

		$map = [];
		$lengths = [];

		foreach ($routes as $route => $routeParams) {
			/** @var array<mixed> $params */
			$params = $routeParams;
			$lengths[$route] = $params['specificity_length'] ?? strlen((string)$route);
			unset($params['specificity_length']);
			$zone = array_shift($params);
			$method = array_shift($params);
			$action = array_shift($params);

			$map[] = [
				'pattern' => (string)$route,
				'zone' => $zone,
				'method' => $method,
				'action' => $action,
				'params' => array_values($params),
			];
		}

		// Sort by specificity
		usort(
			$map, function ($a, $b) use ($lengths) {
				$a_wildcards = substr_count($a['pattern'], '(');
				$b_wildcards = substr_count($b['pattern'], '(');

				if ($a_wildcards !== $b_wildcards) {
					return $a_wildcards <=> $b_wildcards;
				}

				return $lengths[$b['pattern']] <=> $lengths[$a['pattern']];
			}
		);

		return $map;
	}

	/**
	 * Initialize router
	 */
	public static function init(): void {
		if (static::$routes !== null) {
			return;
		}

		$file = getenv('CONFIG_DIR') . '/routes.php';

		if (file_exists($file)) {
			static::$routes = include $file;
		} else {
			static::$routes = static::generateMap();
		}

		static::compile();
	}

	/**
	 * Compile routes for fast matching
	 */
	private static function compile(): void {
		static::$compiled = [];
		if (static::$routes === null) {
			return;
		}

		foreach (static::$routes as $route) {
			/** @var string $pattern */
			$pattern = $route['pattern'];
			static::$compiled[] = [
				'pattern' => $pattern,
				'regex' => self::routeRegex($pattern),
				'zone' => $route['zone'],
				'method' => $route['method'] ?? '',
				'action' => $route['action'],
				'params' => $route['params'] ?? [],
			];
		}
	}

	/**
	 * Anchor a route expression for matching against the entire request path.
	 *
	 * @param string $pattern Route expression without PCRE delimiters.
	 */
	public static function routeRegex(string $pattern): string {
		return '/^' . str_replace('/', '\/', $pattern) . '$/';
	}

	/**
	 * Inspect the compiled route’s capture layout without requiring a matching URL.
	 *
	 * @param string $pattern Raw route expression to wrap with the same delimiters and anchors as runtime routes.
	 * @return array{int,list<string>,bool} Count, inferred names (empty unless fully named), and any named capture.
	 * @throws RuntimeException If PCRE cannot compile or probe the route expression.
	 */
	public static function routeCaptures(string $pattern): array {
		$regex = self::routeRegex($pattern);
		// The empty alternative exposes capture metadata without matching the route itself.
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

		$keys = array_keys($matches);
		$count = sizeof(array_filter($keys, 'is_int')) - 1;
		$names = array_values(array_filter($keys, 'is_string'));
		return [$count, sizeof($names) === $count ? $names : [], $names !== []];
	}

	/**
	 * Select the first matching route in the resolved zone and bind numbered captures in order.
	 *
	 * @param string $url Request URL whose path is matched; an empty path selects the home route.
	 * @param string $host Request host used to resolve a zone; omit to use the default zone.
	 * @return array{action:string,params:array<string,string>,route:string,zone:string,method:string}|null
	 *     Routing metadata and captured values, or null when no route matches.
	 */
	public static function match(string $url, string $host = ''): ?array {
		static::init();

		$clean_url = static::normalizePath($url);
		if ($clean_url === '') {
			$clean_url = 'home';
		}

		$zone = static::getZone($host);

		foreach (static::$compiled ?? [] as $route) {
			/** @var string $routeZone */
			$routeZone = $route['zone'];
			if ($routeZone !== $zone) {
				continue;
			}

			/** @var string $regex */
			$regex = $route['regex'];
			if (preg_match($regex, $clean_url, $matches)) {
				$params = [];
				/** @var array<string> $routeParams */
				$routeParams = $route['params'] ?? [];
				foreach ($routeParams as $i => $param_name) {
					if (!isset($matches[$i + 1])) {
						continue;
					}

					$params[$param_name] = $matches[$i + 1];
				}

				/** @var string $routeAction */
				$routeAction = $route['action'];
				/** @var string $routePattern */
				$routePattern = $route['pattern'];
				/** @var string $routeMethod */
				$routeMethod = $route['method'] ?? '';
				return [
					'action' => $routeAction,
					'params' => $params,
					'route' => $routePattern,
					'zone' => $routeZone,
					'method' => $routeMethod,
				];
			}
		}

		return null;
	}

	private static function normalizePath(string $url): string {
		// A slash-prefixed request target is a path even when it starts with "//".
		$path = str_starts_with($url, '/')
		? substr($url, 0, strcspn($url, '?#'))
		: (parse_url($url, PHP_URL_PATH) ?: '');
		return trim($path, '/');
	}

	/**
	 * Get zone from host
	 */
	private static function getZone(string $host): string {
		/** @var array<string> $zones */
		$zones = config('common.zones');
		if (!$host) {
			return $zones[0] ?? 'www';
		}

		/** @var string $domain */
		$domain = config('common.domain');

		if ($host === $domain) {
			return 'www';
		}

		foreach ($zones as $zone) {
			if ($host === "{$zone}.{$domain}") {
				return $zone;
			}
		}

		return $zones[0] ?? 'www';
	}

	/**
	 * Clear cache
	 */
	public static function clearCache(): void {
		static::$routes = null;
		static::$compiled = null;
	}
}
