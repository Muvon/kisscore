<?php declare(strict_types=1);

/**
 * @phpstan-import-type Param from ParamAnnotation
 * @phpstan-import-type Binding from McpCatalog
 * @phpstan-import-type Publication from McpCatalog
 */
final class Env {
	/** @var string[] */
	protected static array $params = [
		'APP_ENV',
		'APP_DIR',
		'STATIC_DIR',
		'CONFIG_DIR',
		'ENV_DIR',
		'BIN_DIR',
		'RUN_DIR',
		'LOG_DIR',
		'VAR_DIR',
		'TMP_DIR',
	];

	/**
	 * Initialization of Application
	 *
	 * @param ?string $root Project root directory
	 * @return void
	 */
	public static function init(?string $root = null): void {
		static::initConfig($root);
		static::generateActionMap();
		$bindings = static::generateURIMap();
		$imports = static::generateParamMap();
		static::generateMcpToolMap($bindings, $imports);
		static::generateTriggerMap();
		static::generateConfigs();
		McpEndpoint::validateRoutes();
		static::prepareDirs();
		static::pruneLogs();
	}

	/**
	 * Delete dated log files older than LOG_RETENTION_DAYS (default 30, 0 keeps everything).
	 * Runs at every container start, so dated logs never pile up without a host logrotate.
	 * Top-level YYYYMMDD-*.log only: trades/, setups/ and daemons/ are records, not logs.
	 *
	 * @return void
	 */
	public static function pruneLogs(): void {
		// Not `?: 30`: "0" is falsy in PHP and would turn "keep everything" into 30 days.
		$setting = getenv('LOG_RETENTION_DAYS');
		$days = $setting === false || $setting === '' ? 30 : (int)$setting;
		$dir = getenv('LOG_DIR');
		if ($days <= 0 || !is_string($dir) || !is_dir($dir)) {
			return;
		}
		$cutoff = time() - $days * 86400;
		// handleError turns any warning into an exception, and a dozen containers start
		// within the same second at deploy time, so a file may vanish mid-loop.
		set_error_handler(static fn(): bool => true);
		try {
			// YYYYMMDD- prefix: "20" plus six more date digits.
			foreach (glob($dir . '/20??????-*.log') ?: [] as $file) {
				if (filemtime($file) >= $cutoff) {
					continue;
				}
				unlink($file);
			}
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Render the config templates into CONFIG_DIR and compile config.php.
	 *
	 * The prefix of init() that has to happen before config() returns anything:
	 * no action/URI/param/trigger maps, no DB, no session dirs. Split out because
	 * a process that runs BEFORE init — a migration runner, a bootstrap script —
	 * needs a way to make its OWN config current. waitInit() cannot serve that
	 * case: init is the only thing that ever writes the file waitInit waits for,
	 * so a first-in-the-chain process waiting on it waits forever.
	 *
	 * @param ?string $root Project root directory
	 * @return void
	 */
	public static function initConfig(?string $root = null): void {
		static::initLocalEnv($root);
		App::$debug = getenv('APP_ENV') === 'dev';
		App::$log_level = Cli::LEVEL_DEBUG;
		static::configure(getenv('APP_DIR') . '/config/app.yml.tpl');
		static::compileConfig();
	}

	/**
	 * Initialize local env variables from project root
	 *
	 * @param ?string $root Explicit project root directory. If null, uses APP_DIR env or falls back to auto-detection.
	 * @return void
	 */
	public static function initLocalEnv(?string $root = null): void {
		if ($root !== null) {
			$dir = realpath($root);
		} elseif (getenv('APP_DIR')) {
			// Already configured externally (e.g. Docker env.sh)
			return;
		} else {
			// Fallback for standalone dev checkout: __DIR__ is app/core/, go up 2 levels
			$dir = realpath(__DIR__ . '/../../');
		}

		putenv("APP_DIR=$dir/app");
		putenv("STATIC_DIR=$dir/app/static");
		putenv("CONFIG_DIR=$dir/env/etc");
		putenv("ENV_DIR=$dir/env");
		putenv("BIN_DIR=$dir/env/bin");
		putenv("RUN_DIR=$dir/env/run");
		putenv("LOG_DIR=$dir/env/log");
		putenv("VAR_DIR=$dir/env/var");
		putenv("TMP_DIR=$dir/env/tmp");
	}

	// This method should be called in CLI only
	/**
	 * Block until somebody ELSE has rendered the config, then return.
	 *
	 * For a process that starts alongside the one running init(). A process that
	 * is itself first in the boot chain must call initConfig() instead — nothing
	 * else is going to write the file this waits for, and the wait then always
	 * ends in the error below.
	 *
	 * @param int $timeout seconds to wait before giving up
	 * @param ?string $root Project root directory
	 * @return void
	 */
	public static function waitInit(int $timeout = 5, ?string $root = null): void {
		$t = time();
		Env::initLocalEnv($root);
		$cnf_file = getenv('CONFIG_DIR') . '/config.php';
		$tpl_file = getenv('APP_DIR') . '/config/app.yml.tpl';
		do {
			// Re-stat every pass: the point is to observe another process writing.
			if (static::isConfigCurrent($cnf_file, $tpl_file)) {
				return;
			}

			usleep(250000); // 250ms
		} while ((time() - $t) <= $timeout);

		$cnf_ts = file_exists($cnf_file) ? filemtime($cnf_file) : false;
		$tpl_ts = file_exists($tpl_file) ? filemtime($tpl_file) : false;
		Cli::error(
			'Env: config still stale after ' . $timeout . 's' . PHP_EOL
			. '  config:   ' . $cnf_file . ' (' . static::describeMtime($cnf_ts) . ')' . PHP_EOL
			. '  template: ' . $tpl_file . ' (' . static::describeMtime($tpl_ts) . ')' . PHP_EOL
			. 'waitInit() only WAITS; Env::init()/Env::initConfig() is what writes the config. If this'
			. ' process is the one bootstrapping — nothing else is running init — call'
			. ' Env::initConfig($root) instead of waitInit().'
		);
	}

	/**
	 * Is the compiled config at least as new as the template it comes from?
	 *
	 * @param string $cnf_file compiled config path (CONFIG_DIR/config.php)
	 * @param string $tpl_file source template path (APP_DIR/config/app.yml.tpl)
	 * @return bool
	 */
	protected static function isConfigCurrent(string $cnf_file, string $tpl_file): bool {
		$cnf_ts = file_exists($cnf_file) ? filemtime($cnf_file) : false;
		if ($cnf_ts === false) {
			return false;
		}

		$tpl_ts = file_exists($tpl_file) ? filemtime($tpl_file) : false;
		if ($tpl_ts === false) {
			return true; // nothing to render from — whatever config exists is it
		}

		// >=, not >: mtime granularity is one second, so an init that lands in the
		// same second as a template edit is indistinguishable from a stale config.
		// With `>` that tie is a PERMANENT deadlock (only init writes config.php),
		// which is far worse than the one stale boot `>=` can cost.
		return $cnf_ts >= $tpl_ts;
	}

	/**
	 * @param int|false $ts
	 * @return string
	 */
	protected static function describeMtime(int|false $ts): string {
		return $ts === false ? 'missing' : gmdate('Y-m-d H:i:s', $ts) . ' UTC';
	}

	/**
	 * Configure all config templates in dir $template or special $template file
	 *
	 * @param string $template
	 * @param array<string,string> $params
	 * @return void
	 */
	public static function configure(string $template, array $params = []): void {
		// Add default params
		foreach (static::$params as $param) {
			$params['{{' . $param . '}}'] = getenv($param);
		}

		// Add extra params
		$params += [
			'{{DEBUG}}' => (int)App::$debug,
		];

		$files = is_dir($template) ? (glob($template . '/*.tpl') ?: []) : [$template];
		foreach ($files as $file) {
			$content = file_get_contents($file);
			if ($content === false) {
				throw new Exception("Failed to read template file: $file");
			}
			file_put_contents(
				getenv('CONFIG_DIR') . '/' . basename($file, '.tpl'),
				strtr($content, $params)
			);
		}
	}

	/**
	 * Compile config.json into fast php array to include it ready to use optimized config
	 *
	 * @return void
	 */
	protected static function compileConfig(): void {

		$config = static::parseConfig();

		// Iterate to make dot.notation.direct.access
		$Iterator = new RecursiveIteratorIterator(new RecursiveArrayIterator($config));
		foreach ($Iterator as $leaf_value) {
			$keys = [];
			foreach (range(0, $Iterator->getDepth()) as $depth) {
				/** @var int|string $key */
				$key = $Iterator->getSubIterator($depth)->key();
				$keys[] = $key;
			}
			$config[join('.', $keys)] = $leaf_value;
		}

		static::store(getenv('CONFIG_DIR') . '/config.php', $config);
	}

	/**
	 * @return array<string,mixed>
	 */
	protected static function parseConfig(): array {
		$config = [];

		$env = getenv('APP_ENV');
		// Prepare production config replacement
		/** @var array<string,mixed> $parsed */
		$parsed = yaml_parse_file(getenv('CONFIG_DIR') . '/app.yml');
		foreach ($parsed as $group => $block) {
			$group = (string)$group;
			/** @var mixed $block */
			if (str_contains($group, ':') && explode(':', $group)[1] === $env) {
				$origin = (string)strtok($group, ':');
				/** @var array<mixed> $existing */
				$existing = $config[$origin] ?? [];
				/** @var array<mixed> $blockArr */
				$blockArr = $block;
				$config[$origin] = array_merge($existing, $blockArr);
				$group = $origin;
			} else {
				$config[$group] = $block;
			}

			$config = static::appendDotNotationToConfig($config, $group);
		}
		return $config;
	}


	/**
 * Make dot.notation for group access
 *
 * @param array<string,mixed> $config
 * @param string $group
 * @return array<string,mixed>
 */
	protected static function appendDotNotationToConfig(array $config, string $group): array {
		$result = $config;
		/** @var array<string,mixed> $groupData */
		$groupData = $config[$group] ?? [];
		foreach ($groupData as $key => $val) {
			if (str_contains((string)$key, '.')) {
				continue;
			}
			$path = $group . '.' . $key;
			$result[$path] = $val;

			if (!is_array($val)) {
				continue;
			}

			$result = self::recursiveAppendDotNotation($result, $path, $val);
		}

		return $result;
	}

	/**
 * Recursively append dot notation for nested arrays
 *
 * @param array<string,mixed> $config
 * @param string $prefix
 * @param array<mixed> $array
 * @return array<string,mixed>
 */
	protected static function recursiveAppendDotNotation(array $config, string $prefix, array $array): array {
		foreach ($array as $key => $value) {
			$fullKey = $prefix . '.' . $key;
			$config[$fullKey] = $value;

			if (!is_array($value)) {
				continue;
			}

			$config = self::recursiveAppendDotNotation($config, $fullKey, $value);
		}

		return $config;
	}

	/**
	 * Generate the MCP tool catalog from the existing route bindings and action imports.
	 *
	 * @param array<string,Binding> $bindings
	 * @param array<string,list<Param>> $imports
	 */
	protected static function generateMcpToolMap(array $bindings, array $imports): void {
		if (config('mcp.enabled', false) !== true) {
			return;
		}

		$tool_map = McpCatalog::compile($bindings, $imports);
		static::store(McpCatalog::mapFile(), $tool_map);
	}

	/**
	 * Generate all configs for configurable plugins. It includes all plugin/_/configure.php files
	 *
	 * @return void
	 */
	protected static function generateConfigs(): void {
		$configure = function ($file) {
			return include $file;
		};

		foreach (glob(getenv('APP_DIR') . '/config/*/configure.php') ?: [] as $file) {
			$configure($file);
		}
	}

	/**
	 * @return void
	 */
	protected static function prepareDirs(): void {
		static::createSessionDirs();
	}

	/**
	 * @return void
	 */
	protected static function createSessionDirs(): void {
		/** @var string $save_handler */
		$save_handler = config('session.save_handler');
		if ($save_handler !== 'files') {
			return;
		}
		$bits = ini_get('session.sid_bits_per_character');
		$chars = '0123456789abcdef';
		if ($bits >= 5) {
			$chars .= 'ghijklmnopqrstuv';
		}

		if ($bits >= 6) {
			$chars .= 'wxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-,';
		}

		/** @var string $save_path */
		$save_path = config('session.save_path');
		if (!is_dir($save_path)) {
			mkdir($save_path, 0700, true);
		}

		/** @var int $depth */
		$depth = config('session.save_depth');
		if ($depth === 0) {
			return;
		}

		$arrays = [];
		for ($i = 0; $i < $depth; $i++) {
			$arrays["d$i"] = str_split($chars);
		}

		/** @var array<string,string> $paths */
		foreach (array_cartesian($arrays) as $paths) {
			$dir_path = $save_path . '/' . implode('/', $paths);
			if (is_dir($dir_path)) {
				continue;
			}

			mkdir($dir_path, 0700, true);
		}
	}

	/**
	 * Generate URI route map and collect opted-in bindings before route keys can be overwritten.
	 * @return array<string,Binding>
	 */
	protected static function generateURIMap(): array {
		$marked = [];
		$map = [];
		$mcp_zone = config('mcp.enabled', false) === true ? McpCatalog::zone() : null;
		/** @var list<string> $zones */
		$zones = config('common.zones');
		foreach (static::getPHPFiles(getenv('APP_DIR') . '/actions') as $file) {
			[$zone, $method, $publication, $routes] = self::routeAnnotations($file, $zones[0], $mcp_zone);
			$action = static::getActionByFile($file);
			foreach ($routes as $route) {
				[$pattern, $params] = $route;
				if (isset($marked[$pattern]) || ($publication !== null && isset($map[$pattern]))) {
					throw new RuntimeException("$file: duplicate MCP route $pattern");
				}
				if ($publication !== null) {
					$marked[$pattern] = compact('file', 'action', 'method', 'params') + $publication;
				}
				// Copy optional ranking metadata without adding to the legacy binding list.
				$map[$pattern] = [$zone, $method, $action, ...$params] + array_slice($route, 3);
			}
		}
		/** @var string $uri_map_file */
		$uri_map_file = config('common.uri_map_file');
		static::store($uri_map_file, $map);
		return $marked;
	}

	/**
	 * Read an action’s routing metadata and infer omitted bindings from fully named non-published routes.
	 *
	 * @param string $file Action source path to read and identify in diagnostics.
	 * @param string $default Zone to use when the action does not declare one.
	 * @param string|null $mcp_zone Only this zone is checked for MCP publication; null disables publication checks.
	 * @return array{string,string,Publication|null,list<array{string,list<string>,int,specificity_length?:int}>}
	 *     Zone, methods, publication and routes (pattern, bindings, source offset, optional inferred-route length).
	 * @throws RuntimeException On unreadable source, an invalid published route count, or failed capture inspection.
	 * @throws InvalidArgumentException If MCP publication annotations are malformed or duplicated.
	 */
	private static function routeAnnotations(string $file, string $default, ?string $mcp_zone): array {
		$content = file_get_contents($file);
		if ($content === false) {
			throw new RuntimeException("Failed to read file: $file");
		}
		$zone = static::parseZoneAnnotation($content) ?? $default;
		$method = static::parseMethodAnnotation($content);
		$publication = $zone === $mcp_zone ? McpCatalog::publication($content, $file) : null;
		$routes = static::parseRoutes($content);
		if ($publication !== null) {
			if (sizeof($routes) !== 1) {
				throw new RuntimeException("$file: @mcp requires exactly one @route");
			}
			return [$zone, $method, $publication, $routes];
		}

		// Match explicit bindings only within this action, independently of declaration order.
		$declared = [];
		foreach ($routes as [$pattern, $names]) {
			$declared[$pattern][] = $names;
		}

		// Rank inferred routes like numbered ones, leaving literals, classes and PCRE comments intact.
		$named_opener = <<<'REGEX'
~ \\(?:Q.*?(?:\\E|\z)|.) (*SKIP)(*F)
| \[\^?\]?(?:\\.|\[:[a-z]+:\]|[^\\\]])*\] (*SKIP)(*F)
| \(\?\#[^)]*\) (*SKIP)(*F)
| \(\?(?:P?<[a-zA-Z_][a-zA-Z0-9_]*>|'[a-zA-Z_][a-zA-Z0-9_]*')
~xs
REGEX;
		foreach ($routes as $index => [$pattern, $names, $offset]) {
			// Only probe omitted bindings with a possible named opener, not ordinary routes or lookbehinds.
			if ($names !== [] || preg_match("~\\(\\?(?:P?<(?![=!])|')~", $pattern) !== 1) {
				continue;
			}

			try {
				[, $inferred] = Router::routeCaptures($pattern);
			} catch (RuntimeException $e) {
				throw new RuntimeException("$file: Invalid route regex '$pattern': " . $e->getMessage(), 0, $e);
			}
			$routes[$index] = [$pattern, $inferred, $offset];
			// The current declaration's empty list also covers routes with no inferred names.
			if (in_array($inferred, $declared[$pattern], true)) {
				continue;
			}
			$routes[$index]['specificity_length'] = strlen(preg_replace($named_opener, '(', $pattern) ?? $pattern);
		}
		return [$zone, $method, $publication, $routes];
	}

	/**
	 * Read a zone override without applying the project’s default zone.
	 *
	 * @param string $content Action source to scan for a zone annotation.
	 * @return string|null Declared zone, or null when no zone is specified.
	 */
	public static function parseZoneAnnotation(string $content): ?string {
		preg_match('/^\s*\*\s*@zone\s+(\w+)/im', $content, $match);
		return $match[1] ?? null;
	}

	/**
	 * Read the declared routes without resolving capture names.
	 *
	 * @param string $content Action source to scan for route annotations.
	 * @return list<array{string,list<string>,int}> Pattern, explicit binding names and annotation byte offset.
	 */
	public static function parseRoutes(string $content): array {
		preg_match_all(
			'/^\s*\*\s*\K@route\s+([^:]+?)(:(.+))?$/ium',
			$content,
			$matches,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE
		);
		$routes = [];
		foreach ($matches as $match) {
			$params = empty($match[3][0]) ? [] : array_map('trim', explode(',', $match[3][0]));
			$routes[] = [trim($match[1][0]), $params, $match[0][1]];
		}
		return $routes;
	}

	/**
	 * Read the HTTP method restriction shared by map generation and route inventory.
	 *
	 * @param string $content Action source to scan for a method annotation.
	 * @return string Uppercase, comma-separated methods; an empty string means unrestricted.
	 */
	public static function parseMethodAnnotation(string $content): string {
		if (!preg_match('/^\s*\*\s*@method\s+([A-Za-z][A-Za-z,\s]*?)\s*$/im', $content, $m)) {
			return '';
		}
		$parts = preg_split('/[\s,]+/', strtoupper(trim($m[1])), -1, PREG_SPLIT_NO_EMPTY) ?: [];
		return implode(',', $parts);
	}

	/**
	 * Generate action => file_path map
	 *
	 * @return void
	 */
	protected static function generateActionMap(): void {
		$map = [];
		foreach (static::getPHPFiles(getenv('APP_DIR') . '/actions') as $file) {
			$map[static::getActionByFile($file)] = $file;
		}
		/** @var string $action_map_file */
		$action_map_file = config('common.action_map_file');
		static::store($action_map_file, $map);
	}

	/**
	 * Generate parameters map from annotations in actions and triggers files
	 *
	 * @return array<string,list<Param>> Action imports.
	 */
	protected static function generateParamMap(): array {
		/** @var string $param_map_file */
		$param_map_file = config('common.param_map_file');
		/** @var string $trigger_param_file */
		$trigger_param_file = config('common.trigger_param_file');
		$actions = static::extractParamsFromFiles(getenv('APP_DIR') . '/actions');
		static::store($param_map_file, $actions);
		static::store($trigger_param_file, static::extractParamsFromFiles(getenv('APP_DIR') . '/triggers'));
		return $actions;
	}

	/**
	 * @param string $dir
	 * @return array<string,list<Param>>
	 */
	protected static function extractParamsFromFiles(string $dir): array {
		$map = [];
		foreach (static::getPHPFiles($dir) as $file) {
			$content = file_get_contents($file);
			if ($content === false) {
				continue;
			}
			$params = ParamAnnotation::parse($content, $file);
			if ($params === []) {
				continue;
			}
			$map[$file] = $params;
		}
		return $map;
	}

	/**
	 * Generate trigger map to be called on some event
	 *
	 * @return void
	 */
	protected static function generateTriggerMap(): void {
		$map = [];
		foreach (static::getPHPFiles(getenv('APP_DIR') . '/triggers') as $file) {
			$content = file_get_contents($file);
			if ($content === false) {
				continue;
			}
			if (!preg_match_all('/^\s*\*\s*@event\s+([^\$]+?)$/ium', $content, $m)) {
				continue;
			}

			foreach (array_keys($m[0]) as $k) {
				$pattern = trim($m[1][$k]);
				if (!isset($map[$pattern])) {
					$map[$pattern] = [];
				}
				$map[$pattern] = array_merge($map[$pattern], [$file]);
			}
		}
		/** @var string $trigger_map_file */
		$trigger_map_file = config('common.trigger_map_file');
		static::store($trigger_map_file, $map);
	}

	/**
	 * @param string $file
	 * @return string
	 */
	protected static function getActionByFile(string $file): string {
		return substr(trim(str_replace(getenv('APP_DIR') . '/actions', '', $file), '/'), 0, -4);
	}

	/**
	 * Helper for getting list of all php files in dir
	 * @param string $dir
	 * @return string[]
	 */
	public static function getPHPFiles(string $dir): array {
		assert(is_dir($dir));
		// Recursively collect *.php, following symlinks (replaces `find -L`) — no
		// shell dependency, portable, and immune to spaces/quoting in $dir.
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator(
				$dir,
				FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS
			)
		);
		$files = [];
		foreach ($iterator as $file) {
			/** @var SplFileInfo $file */
			if (!$file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}
			$files[] = $file->getPathname();
		}
		return $files;
	}

	/**
	 * This function uses for store variable in php file for next load
	 * Its much faster than parse and encode jsons or whatever
	 *
	 * @param string $file
	 * @param mixed $data
	 * @return bool
	 */
	protected static function store(string $file, mixed $data): bool {
		return !!file_put_contents($file, '<?php return ' . var_export($data, true) . ';');
	}

	/**
	 * @param string $file
	 * @return array<mixed>
	 */
	public static function load(string $file): array {
		assert(is_file($file));
		return include $file;
	}
}
