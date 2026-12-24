<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ActionCheckTest extends TestCase {
	private string $project;

	protected function setUp(): void {
		$this->project = sys_get_temp_dir() . "/kisscore check '" . bin2hex(random_bytes(8));
		mkdir($this->project, 0700);
	}

	protected function tearDown(): void {
		$entries = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($this->project, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($entries as $entry) {
			if ($entry->isDir() && !$entry->isLink()) {
				rmdir($entry->getPathname());
			} else {
				unlink($entry->getPathname());
			}
		}
		rmdir($this->project);
	}

	public static function layouts(): iterable {
		yield 'copied' => ['bin/init', 'vendor/muvon/kisscore', 'app/actions'];
		yield 'installed' => ['vendor/muvon/kisscore/bin/init', 'vendor/muvon/kisscore', 'app/actions'];
		yield 'framework' => ['bin/init', '', 'skel/app/actions'];
	}

	#[DataProvider('layouts')]
	public function testValidRoutesWithoutInitializing(string $init, string $package, string $actions): void {
		$this->install($init, $package);
		mkdir($this->project . '/' . $actions, 0700, true);
		file_put_contents($this->project . '/' . $actions . '/items.php', <<<'PHP'
<?php
/**

 * @route items/(?=\d)(?<number>\d+)/([()])?: id, bracket
 * @route plain
 * @param int $id=1
 * @var string $bracket="("
 */
throw new RuntimeException('Action code must not be executed');
PHP);
		$this->assertSame([0, "Actions checked: 1, errors: 0, warnings: 0\n"], $this->check($init));
	}

	/**
	 * Verify route inventory and diagnostics without bootstrapping the application in any installation layout.
	 *
	 * @param string $init Project-relative initializer path used to place the sibling routes executable.
	 * @param string $package Project-relative framework package path; empty for the framework checkout.
	 * @param string $actions Project-relative source directory whose paths should appear in the inventory.
	 */
	#[DataProvider('layouts')]
	public function testInventoryShowsEveryDeclarationWithoutInitializing(string $init, string $package, string $actions): void {
		$this->install($init, $package);
		$routes = dirname($init) . '/routes';
		copy(dirname(__DIR__) . '/bin/routes', $this->project . '/' . $routes);
		chmod($this->project . '/' . $routes, 0755);
		mkdir($this->project . '/' . $actions, 0700, true);
		mkdir($this->project . '/env/etc', 0700, true);
		file_put_contents($this->project . '/env/etc/config.php', "<?php throw new RuntimeException('Do not configure');");
		$this->assertSame([0, ''], $this->runCommand(['./' . $routes]));
		file_put_contents($this->project . '/' . $actions . '/z.php', <<<'PHP'
<?php
/**
 * @route item/(?<id>\d+): other
 * @zone api
 * @method get, post
 * @var int $other=0
 */
throw new RuntimeException('Do not run action');
PHP);
		file_put_contents($this->project . '/' . $actions . '/a.php', <<<'PHP'
<?php
/**
 * @route item/(?<id>\d+)
 * @route item/(?<id>\d+)
 * @route items
 * @var string $format="json"
 * @param int $id
 * @var ?string $goal
 * @var 'on'|'off'|null $state
 */
throw new RuntimeException('Do not run action');
PHP);

		[$status, $output] = $this->runCommand(['./' . $routes]);
		$this->assertSame(1, $status);
		$this->assertSame(
			"$actions/a.php:3  ANY  zone=<default>  item/(?<id>\\d+)\n"
			. "  captures: 1; bindings: id\n  import: string \$format = 'json'\n  import: int \$id\n"
			. "  import: ?string \$goal\n  import: 'on'|'off'|null \$state\n"
			. "$actions/a.php:4  ANY  zone=<default>  item/(?<id>\\d+)\n"
			. "  captures: 1; bindings: id\n  import: string \$format = 'json'\n  import: int \$id\n"
			. "  import: ?string \$goal\n  import: 'on'|'off'|null \$state\n"
			. "$actions/a.php:5  ANY  zone=<default>  items\n"
			. "  captures: 0; bindings: (none)\n  import: string \$format = 'json'\n  import: int \$id\n"
			. "  import: ?string \$goal\n  import: 'on'|'off'|null \$state\n"
			. "$actions/z.php:3  GET,POST  zone=api  item/(?<id>\\d+)\n"
			. "  captures: 1; bindings: other\n  import: int \$other = 0\n"
			. "error: $actions/z.php:3: Duplicate route 'item/(?<id>\\d+)'; first defined at $actions/a.php:3.\n",
			$output
		);
		$this->assertSame([$status, $output], $this->runCommand(['./' . $routes]));
	}

	public function testOfflineCommandsWarnThatNamedRoutesCannotBePublishedToMcp(): void {
		$this->install('bin/init', 'vendor/muvon/kisscore');
		copy(dirname(__DIR__) . '/bin/routes', $this->project . '/bin/routes');
		mkdir($this->project . '/app/actions', 0700, true);
		file_put_contents($this->project . '/app/actions/tool.php', <<<'PHP'
<?php
/**
 * @mcp
 * @zone elsewhere
 * @route tool/(?<id>\d+)
 * @route tool-mixed/([a-z]+)/(?P<number>\d+): slug, id
 * @route tool-compatible/(\d+): id
 * @var int $id
 * @var string $slug
 */
PHP);
		file_put_contents($this->project . '/app/actions/http.php', <<<'PHP'
<?php
/**
 * @route http/(?<id>\d+)
 * @var int $id
 */
return '/**
 * @mcp
 */';
PHP);
		[$status, $check_output] = $this->check('bin/init');
		$this->assertSame(0, $status);
		[$status, $route_output] = $this->runCommand([PHP_BINARY, 'bin/routes']);
		$this->assertSame(0, $status);
		foreach ([$check_output, $route_output] as $output) {
			$this->assertSame(2, substr_count($output, 'incompatible with MCP'));
			$this->assertStringContainsString('warning: app/actions/tool.php:5:', $output);
			$this->assertStringContainsString('warning: app/actions/tool.php:6:', $output);
		}
		$this->assertStringContainsString('Actions checked: 2, errors: 0, warnings: 2', $check_output);
		$this->assertStringContainsString('captures: 1; bindings: id', $route_output);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testCompiledHttpRoutesMatchNamedAndExplicitCaptures(): void {
		mkdir($this->project . '/app/actions', 0700, true);
		file_put_contents($this->project . '/app/actions/items.php', <<<'PHP'
<?php
/**
 * @route named/(?<zeta>\d+)/(?P<alpha>[a-z]+)
 * @route optional/(?<id>\d+)-?(?<label>[a-z]+)?
 * @route alias/(?<id>\d+): other
 * @route mixed/(?<id>\d+)/([a-z]+)
 * @route mixed-last/(\d+)/(?<label>[a-z]+)
 * @route item/static/(\d+): id
 * @route item/(?<fallback_value>.+)
 * @route old/static/(\d+): id
 * @route old/(?<fallback_value>.+): explicit_value
 * @route python/static/(\d+): id
 * @route python/(?P<fallback_value>.+)
 * @route quoted/static/(\d+): id
 * @route quoted/(?'fallback_value'.+)
 * @route ordinary/static/(\d+): id
 * @route ordinary/(.+): fallback_value
 * @route explicit-first/static/(\d+): id
 * @route explicit-first/(?<fallback_value>.+): fallback_value
 * @route explicit-first/(?<fallback_value>.+)
 * @route inferred-first/static/(\d+): id
 * @route inferred-first/(?<fallback_value>.+)
 * @route inferred-first/(?<fallback_value>.+): fallback_value
 * @route different/static/(\d+): id
 * @route different/(?<fallback_value>.+): other
 * @route different/(?<fallback_value>.+)
 * @route cross-explicit/(?<id>\d+): id
 * @route cross-inferred/(?<id>\d+)
 * @route invalid/(
 * @var string $alpha
 * @var int $zeta
 */
throw new RuntimeException('Do not run action');
PHP);
		$other = $this->project . '/app/actions/other.php';
		$cross_routes = <<<'PHP'
<?php
/**
 * @route cross-explicit/(?<id>\d+)
 * @route cross-inferred/(?<id>\d+): id
 */
PHP;
		file_put_contents($other, $cross_routes);
		file_put_contents($this->project . '/app/actions/tool.php', <<<'PHP'
<?php
/**
 * @route tool/(?<id>\d+)
 * @zone api
 * @mcp
 */
PHP);
		$config = [
			'common.uri_map_file' => $this->project . '/uri.php',
			'common.zones' => ['www', 'api'],
			'mcp.enabled' => true,
			'mcp.zone' => 'api',
		];
		file_put_contents($this->project . '/config.php', '<?php return ' . var_export($config, true) . ';');
		putenv('CONFIG_DIR=' . $this->project);
		putenv('APP_DIR=' . $this->project . '/app');

		$generate = new ReflectionMethod(Env::class, 'generateURIMap');
		$this->assertSame([], $generate->invoke(null)['tool/(?<id>\d+)']['params']);
		$map = Env::load($this->project . '/uri.php');
		$this->assertSame(['www', '', 'items'], $map['invalid/(']);
		$this->assertSame(['www', '', 'items', 'explicit_value'], $map['old/(?<fallback_value>.+)']);
		unset($map['invalid/(']);
		file_put_contents($this->project . '/uri.php', '<?php return ' . var_export($map, true) . ';');
		$this->assertSame(['zeta' => '42', 'alpha' => 'abc'], Router::match('/named/42/abc')['params'] ?? null);
		$this->assertSame(['id' => '42'], Router::match('/optional/42')['params'] ?? null);
		$this->assertSame(['id' => '42', 'label' => 'abc'], Router::match('/optional/42-abc')['params'] ?? null);
		$this->assertSame(['other' => '42'], Router::match('/alias/42')['params'] ?? null);
		$this->assertSame([], Router::match('/mixed/42/abc')['params'] ?? null);
		$this->assertSame([], Router::match('/mixed-last/42/abc')['params'] ?? null);

		foreach (['item', 'python', 'quoted', 'ordinary'] as $prefix) {
			$this->assertSame(['id' => '42'], Router::match("/$prefix/static/42")['params'] ?? null);
			$this->assertSame(['fallback_value' => 'other'], Router::match("/$prefix/other")['params'] ?? null);
		}
		$this->assertSame(['explicit_value' => 'static/42'], Router::match('/old/static/42')['params'] ?? null);
		foreach (['explicit-first', 'inferred-first'] as $prefix) {
			$this->assertSame(['www', '', 'items', 'fallback_value'], $map["$prefix/(?<fallback_value>.+)"]);
			$this->assertSame(['fallback_value' => 'static/42'], Router::match("/$prefix/static/42")['params'] ?? null);
		}
		$this->assertSame(['id' => '42'], Router::match('/different/static/42')['params'] ?? null);

		$action_files = Env::getPHPFiles($this->project . '/app/actions');
		$other_index = array_search($other, $action_files, true);
		$items_index = array_search($this->project . '/app/actions/items.php', $action_files, true);
		$other_is_last = $other_index > $items_index;
		$last_action = $other_is_last ? 'other' : 'items';
		$last_explicit = $other_is_last ? 'cross-inferred' : 'cross-explicit';
		$last_inferred = $other_is_last ? 'cross-explicit' : 'cross-inferred';
		$this->assertSame(['www', '', $last_action, 'id'], $map[$last_explicit . '/(?<id>\d+)']);
		$this->assertSame($last_action, $map[$last_inferred . '/(?<id>\d+)'][2]);
		$this->assertArrayHasKey('specificity_length', $map[$last_inferred . '/(?<id>\d+)']);

		file_put_contents($this->project . '/app/actions/invalid.php', '<?php' . "\n/**\n * @route invalid/(?<id>\\d+)(\n */");
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("Invalid route regex 'invalid/(?<id>\\d+)('");
		$generate->invoke(null);
	}

	public static function sameActionBindings(): iterable {
		yield 'exact repeat' => [
			'id',
			0,
			"Actions checked: 1, errors: 0, warnings: 0\n",
		];
		yield 'conflicting capture name' => [
			'other',
			1,
			"error: app/actions/user.php:6: Duplicate route 'user/(\d+)'; first defined at app/actions/user.php:3.\n"
			. "Actions checked: 1, errors: 1, warnings: 0\n",
		];
	}

	#[DataProvider('sameActionBindings')]
	public function testRoutesCanAliasOneAction(string $name, int $status, string $output): void {
		$this->install('bin/init', 'vendor/muvon/kisscore');
		mkdir($this->project . '/app/actions', 0700, true);
		$source = <<<'PHP'
<?php
/**
 * @route user/(\d+): id
 * @route users/(\d+): id
 * @route profile/(\d+): id
 * @route user/(\d+): %s
 * @var int $id
 * @var int $other
 */
PHP;
		file_put_contents($this->project . '/app/actions/user.php', sprintf($source, $name));

		$this->assertSame([$status, $output], $this->check('bin/init'));
	}

	public function testErrorsReportLocationsAndNonzeroStatus(): void {
		$this->install('bin/init', 'vendor/muvon/kisscore');
		mkdir($this->project . '/app/actions', 0700, true);
		// Write z first to exercise lexical order rather than filesystem order.
		file_put_contents($this->project . '/app/actions/z.php', <<<'PHP'
<?php
/**
 * @route items/(\d+): id
 * @route broken/(
 * @route unbound/(\d+)
 * @route too-many/(\d+): id, extra
 * @param int $id="wrong"
 * @var $label=someFunction()
 */
PHP);
		file_put_contents($this->project . '/app/actions/a.php', <<<'PHP'
<?php
/**

 * @route items/(\d+): id
 * @var int $id
 */
PHP);

		[$status, $output] = $this->check('bin/init');
		$this->assertSame(1, $status);
		$this->assertStringContainsString('error: app/actions/z.php:7: $id expects int, got string default', $output);
		$this->assertStringContainsString('error: app/actions/z.php:8: $label: expected a literal default', $output);
		$this->assertStringContainsString(
			"error: app/actions/z.php:3: Duplicate route 'items/(\d+)'; first defined at app/actions/a.php:4.",
			$output
		);
		$this->assertStringContainsString("error: app/actions/z.php:4: Invalid route regex 'broken/(':", $output);
		$this->assertStringContainsString(
			"app/actions/z.php:5: Route 'unbound/(\d+)' (captures: 1, names: 0): supply one name per capture.",
			$output
		);
		$this->assertStringContainsString(
			"app/actions/z.php:6: Route 'too-many/(\d+)' (captures: 1, names: 2): remove excess names: extra.",
			$output
		);
		$this->assertStringEndsWith("Actions checked: 2, errors: 6, warnings: 0\n", $output);
		$this->assertSame([$status, $output], $this->check('bin/init'));
	}

	public static function duplicateCaptureDefaults(): iterable {
		yield 'valid default' => ['1', 1];
		yield 'invalid default' => ['"wrong"', 2];
	}

	#[DataProvider('duplicateCaptureDefaults')]
	public function testDuplicateCaptureNamesAreErrors(string $default, int $errors): void {
		$this->install('bin/init', 'vendor/muvon/kisscore');
		mkdir($this->project . '/app/actions', 0700, true);
		$source = <<<'PHP'
<?php
/**
 * @route pair/(\d+)/(\d+): id, id
 * @var int $id=%s
 */
PHP;
		file_put_contents($this->project . '/app/actions/pair.php', sprintf($source, $default));

		[$status, $output] = $this->check('bin/init');
		$this->assertSame(1, $status);
		$this->assertStringContainsString(
			"error: app/actions/pair.php:3: Route 'pair/(\d+)/(\d+)' repeats capture name 'id'; use distinct names.",
			$output
		);
		$this->assertStringEndsWith("Actions checked: 1, errors: $errors, warnings: 0\n", $output);
	}

	public function testTrailingColonIsReportedOnlyByCheck(): void {
		$this->install('bin/init', 'vendor/muvon/kisscore');
		mkdir($this->project . '/app/actions', 0700, true);
		$source = <<<'PHP'
<?php
/**
 * @route items/(\d+):
 */
PHP;
		file_put_contents($this->project . '/app/actions/items.php', $source);

		$this->assertSame([], Env::parseRoutes($source));
		[$status, $output] = $this->check('bin/init');
		$this->assertSame(1, $status);
		$this->assertStringContainsString(
			'error: app/actions/items.php:3: Malformed @route: supply capture names after the colon or remove it.',
			$output
		);
		$this->assertStringEndsWith("Actions checked: 1, errors: 1, warnings: 0\n", $output);
	}

	public function testMissingAnnotationIsOnlyAWarning(): void {
		$this->install('bin/init', 'vendor/muvon/kisscore');
		mkdir($this->project . '/app/actions', 0700, true);
		file_put_contents($this->project . '/app/actions/show.php', <<<'PHP'
<?php
/**
 * @route items/(\d+): id
 */
return Input::get('id');
PHP);

		[$status, $output] = $this->check('bin/init');
		$this->assertSame(0, $status);
		$this->assertStringContainsString(
			"warning: app/actions/show.php:3: Route 'items/(\d+)' capture 'id' is not imported;"
			. ' add @var or @param, or read it explicitly with Input::get().',
			$output
		);
		$this->assertStringEndsWith("Actions checked: 1, errors: 0, warnings: 1\n", $output);
	}

	private function install(string $init, string $package): void {
		$source = dirname(__DIR__);
		$core = $this->project . '/' . ($package === '' ? '' : $package . '/') . 'app';
		mkdir($core, 0700, true);
		symlink($source . '/app/core', $core . '/core');
		mkdir($this->project . '/' . dirname($init), 0700, true);
		copy($source . '/bin/init', $this->project . '/' . $init);
		if ($package !== '') {
			file_put_contents($this->project . '/vendor/autoload.php', "<?php throw new RuntimeException('Do not autoload');");
		}
	}

	/**
	 * Invoke the initializer’s check mode without requiring an executable fixture.
	 *
	 * @param string $init Project-relative path to the initializer in the layout under test.
	 * @return array{int,string} Exit status and combined CLI output.
	 */
	private function check(string $init): array {
		return $this->runCommand(['bash', $init, '--check']);
	}

	/**
	 * Run a fixture command and verify it leaves the project tree and initialization sentinel unchanged.
	 *
	 * @param list<string> $command Executable and arguments to run directly from the fixture project root.
	 * @return array{int,string} Exit status and combined stdout and stderr.
	 */
	private function runCommand(array $command): array {
		$before = $this->projectTree();
		$sentinel = file_exists('/.inited');
		$process = proc_open(
			$command,
			[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
			$pipes,
			$this->project
		);
		$this->assertIsResource($process);
		$output = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		$status = proc_close($process);
		clearstatcache(true, '/.inited');
		$this->assertSame($sentinel, file_exists('/.inited'));
		$this->assertSame($before, $this->projectTree());
		$this->assertIsString($output);
		return [$status, $output];
	}

	/** @return array<string,string> */
	private function projectTree(): array {
		$entries = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($this->project, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::SELF_FIRST
		);
		$tree = [];
		foreach ($entries as $entry) {
			$path = $entry->getPathname();
			$tree[$path] = $entry->isFile() ? (string)sha1_file($path) : $entry->getType();
		}
		ksort($tree);
		return $tree;
	}
}
