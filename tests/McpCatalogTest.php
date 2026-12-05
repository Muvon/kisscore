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

	public function testSummaryKeepsEveryProseLineBeforeTheFirstTag(): void {
		$source = "<?php\n/**\n * Show one user.\n * Use for profile pages.\n *\n * Returns the public fields only.\n * @mcp readonly\n * @var int \$id User ID.\n */";
		$publication = McpCatalog::publication($source, '/show.php');
		$this->assertSame("Show one user. Use for profile pages.\nReturns the public fields only.", $publication['summary'] ?? null);
		$this->assertSame('One line.', McpCatalog::publication("<?php\n/** One line.\n * @mcp\n */", '/show.php')['summary'] ?? null);
	}

	public function testArgumentWithoutDefaultIsRequiredAndDefaultIsPublished(): void {
		$binding = ['file' => '/show.php', 'action' => 'user/show', 'summary' => '', 'method' => '', 'params' => ['id']];
		$imports = ['/show.php' => [
			['name' => 'id', 'type' => 'int', 'default' => null],
			['name' => 'limit', 'type' => 'int', 'default' => null, 'description' => 'Rows to return.'],
			['name' => 'page', 'type' => 'int', 'default' => '0', 'description' => 'Page.'],
			['name' => 'ratio', 'type' => 'float', 'default' => '1.5'],
			['name' => 'full', 'type' => 'bool', 'default' => 'false'],
			['name' => 'q', 'type' => 'string', 'default' => ''],
			['name' => 'tags', 'type' => 'array', 'default' => '[]'],
		]];
		$tool = McpCatalog::compile(['users/(\\d+)' => $binding], $imports)['user_show'];
		$this->assertSame(['id', 'limit'], $tool['required']);
		$this->assertSame(['type' => 'integer', 'description' => 'Rows to return.'], $tool['properties']['limit']);
		$this->assertSame(['type' => 'integer', 'description' => 'Page.', 'default' => 0], $tool['properties']['page']);
		$this->assertSame(1.5, $tool['properties']['ratio']['default'] ?? null);
		$this->assertSame(false, $tool['properties']['full']['default'] ?? null);
		$this->assertSame('', $tool['properties']['q']['default'] ?? null);
		$this->assertSame([], $tool['properties']['tags']['default'] ?? null);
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
