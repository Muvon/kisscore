<?php declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Plugin\Data\Model;

/** @extends Model<array<string,mixed>> */
abstract class FieldsCacheModel extends Model {
	public static function incremental(): bool {
		return (new static)->isIncrementalId();
	}

	public function getId(): int|string {
		/** @var int|string */
		return $this->data['id'] ?? 0;
	}

	public function setId(int|string $id): static {
		$this->data['id'] = $id;
		return $this;
	}

	protected static function generateId(string $value = ''): int|string {
		return 1;
	}

	protected static function dbShardId(string $value): int|string {
		return 0;
	}

	protected static function getShardKey(): string {
		return '';
	}
}

final class FieldsCacheCounter extends FieldsCacheModel {}
final class FieldsCacheLedger extends FieldsCacheModel {}
final class FieldsCacheMissing extends FieldsCacheModel {}

// fields() reads ENV_DIR/etc/model/<class>.php, the cache generateFieldsCache writes.
final class ModelFieldsCacheTest extends TestCase {
	private static string $dir;
	private static string|false $env_dir;

	public static function setUpBeforeClass(): void {
		self::$env_dir = getenv('ENV_DIR');
		self::$dir = sys_get_temp_dir() . '/kisscore-fields-' . bin2hex(random_bytes(6));
		mkdir(self::$dir . '/etc/model', 0700, true);
		putenv('ENV_DIR=' . self::$dir);
		$id = ['type' => 'bigint', 'null' => 'NO', 'default' => null];
		self::cache(FieldsCacheCounter::class, [true, ['id'], ['id' => $id]]);
		self::cache(FieldsCacheLedger::class, [false, ['id', 'note'], ['id' => $id, 'note' => ['type' => 'varchar', 'null' => 'NO', 'default' => '']]]);
	}

	public static function tearDownAfterClass(): void {
		array_map('unlink', glob(self::$dir . '/etc/model/*.php') ?: []);
		rmdir(self::$dir . '/etc/model');
		rmdir(self::$dir . '/etc');
		rmdir(self::$dir);
		putenv(self::$env_dir === false ? 'ENV_DIR' : 'ENV_DIR=' . self::$env_dir);
	}

	/** @param array{bool,list<string>,array<string,mixed>} $cache */
	private static function cache(string $class, array $cache): void {
		$path = self::$dir . '/etc/model/' . str_replace('\\', '_', $class) . '.php';
		file_put_contents($path, '<?php return ' . var_export($cache, true) . ';' . PHP_EOL);
	}

	public function testEachModelKeepsItsOwnAutoIncrementFlag(): void {
		self::assertSame(['id'], FieldsCacheCounter::fields());
		self::assertSame(['id', 'note'], FieldsCacheLedger::fields());
		// One static for every model let the last cache loaded decide for all of them.
		self::assertTrue(FieldsCacheCounter::incremental());
		self::assertFalse(FieldsCacheLedger::incremental());
	}

	public function testACacheAnotherPathAlreadyIncludedStillLoads(): void {
		$path = self::$dir . '/etc/model/FieldsCacheMissing.php';
		self::cache(FieldsCacheMissing::class, [false, ['id'], ['id' => ['type' => 'bigint', 'null' => 'NO', 'default' => null]]]);
		include_once $path;
		self::assertSame(['id'], FieldsCacheMissing::fields());
	}

	public function testAMissingCacheFailsNamingItsPath(): void {
		$Model = new class extends FieldsCacheModel {};
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Model field cache is missing: ' . self::$dir . '/etc/model/');
		$Model::fields();
	}
}
