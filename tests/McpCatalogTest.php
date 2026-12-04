<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpCatalogTest extends TestCase {
	public function testOnlyBareDocMarkerPublishes(): void {
		$this->assertNull(McpCatalog::summary("<?php\n/*\n * @mcp\n */"));
		$this->assertNull(McpCatalog::summary("<?php\n/**\n * @mcp off\n */"));
		$this->assertSame('Summary.', McpCatalog::summary("<?php\n/**\n * Summary.\n * @mcp\n */"));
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
