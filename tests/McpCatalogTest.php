<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpCatalogTest extends TestCase {
	public function testOnlyDocMarkerPublishes(): void {
		$this->assertNull(McpCatalog::publication("<?php\n/*\n * @mcp readonly\n */", '/show.php'));
		$this->assertNull(McpCatalog::publication("<?php \$s = '/**\n * @mcp\n */';", '/show.php'));
		$source = "<?php\r\n/**\r\n * Summary.\r\n * @mcp\r\n */";
		$publication = McpCatalog::publication($source, '/show.php');
		$this->assertSame(['summary' => 'Summary.', 'annotations' => []], $publication);
	}

	public static function invalidTags(): iterable {
		yield ['off'];
		yield ['readonly,additive'];
		yield ['additive,destructive'];
		yield ['openworld,closedworld'];
		yield ['closedworld,closedworld'];
		yield ['idempotent,'];
		yield ["readonly\n * @mcp"];
	}

	#[DataProvider('invalidTags')]
	public function testRejectsInvalidTag(string $tag): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('/show.php:');
		McpCatalog::publication("<?php\n/**\n * @mcp $tag\n */", '/show.php');
	}

	public static function ambiguousBindings(): iterable {
		yield 'compound capture' => ['users/u(\\d+)', ['id'], '', []];
		yield 'spans segments' => ['users/(.*)', ['id'], '', []];
		yield 'lost capture' => ['users/(\\d+)', [], '', []];
		yield 'unnamed capture' => ['users', ['id'], '', []];
		yield 'multiple verbs' => ['users', [], 'GET,POST', []];
		yield 'unknown import' => ['users', [], '', [['name' => 'id', 'type' => 'object']]];
	}

	#[DataProvider('ambiguousBindings')]
	public function testRejectsInvalidBinding(string $pattern, array $params, string $method, array $imports): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('/show.php:');
		$binding = [
			'file' => '/show.php', 'action' => 'user/show', 'summary' => '',
			'method' => $method, 'params' => $params,
		];
		McpCatalog::compile([$pattern => $binding], ['/show.php' => $imports]);
	}

	public function testToolNameCollision(): void {
		$binding = ['file' => '/show.php', 'summary' => '', 'method' => '', 'params' => []];
		$this->expectExceptionMessage('duplicate or invalid MCP tool name: user_show');
		$bindings = [
			'a' => $binding + ['action' => 'user/show'],
			'b' => $binding + ['action' => 'user_show'],
		];
		McpCatalog::compile($bindings, []);
	}
}
