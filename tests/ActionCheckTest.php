<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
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

	/** @return array{int,string} */
	private function check(string $init): array {
		$before = $this->projectTree();
		$sentinel = file_exists('/.inited');
		$process = proc_open(
			['bash', $init, '--check'],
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
