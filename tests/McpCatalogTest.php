<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class McpCatalogTest extends TestCase {
	/**
	 * Exercise the MCP refusal catch with real action execution.
	 *
	 * @param string $kind Refusal source or object context shape.
	 * @param mixed $context Original failure context for value cases.
	 * @param string $expected Public MCP text, including context when applicable.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('refusalCases')]
	public function testActionRefusalText(string $kind, mixed $context, string $expected): void {
		$refuse = static function () use ($kind, $context): mixed {
			if ($kind === 'manual') {
				throw new ResultError('e_refused: already formatted');
			}
			if ($kind === 'object' || $kind === 'nested object') {
				$Object = new class implements JsonSerializable {
					private int $calls = 0;

					public function jsonSerialize(): int {
						return ++$this->calls;
					}
				};
				$context = $kind === 'object' ? $Object : ['context' => [$Object]];
			}

			return err('e_bad', $context)->unwrap();
		};
		Router::init();
		putenv('CONFIG_DIR=' . __DIR__ . '/fixtures/http');
		$action_map = new ReflectionProperty(App::class, 'action_map');
		$action_map->setValue(null, ['users/get' => __DIR__ . '/fixtures/http/mcp-refusal.php']);
		$execute = new ReflectionMethod(McpTools::class, 'execute');
		$result = $execute->invoke(
			new McpTools([], 'api.example.com'),
			['method' => 'POST'],
			[],
			(object)['refuse' => $refuse],
			'127.0.0.1',
			'/users/42'
		);

		self::assertTrue($result->isError);
		self::assertSame('text', $result->content[0]->type);
		self::assertSame($expected, $result->content[0]->text);
	}

	/** @return iterable<string, array{string, mixed, string}> Refusal kind, input context and expected MCP text. */
	public static function refusalCases(): iterable {
		yield 'manual refusal' => ['manual', null, 'e_refused: already formatted'];
		foreach ([null, false, 0, '', '0', []] as $index => $context) {
			yield 'falsey context ' . $index => ['value', $context, 'e_bad'];
		}
		yield 'flat array' => ['value', ['id' => 7, 'extra' => null], 'e_bad: {"id":7,"extra":null}'];
		yield 'nested scalars' => ['value', [[0]], 'e_bad: [[0]]'];
		yield 'readable text' => ['value', ['name' => 'Привет', 'url' => 'https://a/b'], 'e_bad: {"name":"Привет","url":"https://a/b"}'];
		yield 'nested readable text' => ['value', ['a' => ['b' => ['Привет/']]], 'e_bad: {"a":{"b":["Привет/"]}}'];
		yield 'broken bytes' => ['value', ["a\xFFb"], 'e_bad: ["ab"]'];
		yield 'direct object' => ['object', null, 'e_bad: 1'];
		yield 'nested object' => ['nested object', null, 'e_bad: {"context":[1]}'];
	}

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

	public function testTitleIsPublishedBesideTheSummary(): void {
		$doc = static fn(string $tags): string => "<?php\n/**\n * Show one user.\n$tags * @mcp readonly\n */";
		$publication = McpCatalog::publication($doc(" * @title  Show a user \n"), '/show.php') ?? [];
		$this->assertSame(['Show one user.', 'Show a user'], [$publication['summary'], $publication['title'] ?? null]);
		$this->assertSame(['readOnlyHint' => true, 'destructiveHint' => false], $publication['annotations']);
		$this->assertArrayNotHasKey('title', McpCatalog::publication($doc(''), '/show.php') ?? []);
		$binding = ['file' => '/show.php', 'action' => 'user/show', 'method' => '', 'params' => []] + $publication;
		$this->assertSame('Show a user', McpCatalog::compile(['users' => $binding], [])['user_show']['title'] ?? null);
		foreach ([" * @title\n", " * @title a\n * @title b\n"] as $tags) {
			try {
				$_ = McpCatalog::publication($doc($tags), '/show.php');
				self::fail('accepted: ' . $tags);
			} catch (InvalidArgumentException $e) {
				$this->assertSame('/show.php: expected one @title with a text', $e->getMessage());
			}
		}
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

	public function testNullableIsOptionalWithoutADefaultAndValuesArePublished(): void {
		$binding = ['file' => '/show.php', 'action' => 'user/show', 'summary' => '', 'method' => '', 'params' => []];
		$source = <<<'SOURCE'
<?php
/**
 * @var ?string $goal
 * @var 'on'|'off'|null $state
 * @var 'a'|'b' $kind
 * @var 'a'|'b' $sort='b'
 */
SOURCE;
		$imports = ['/show.php' => ParamAnnotation::parse($source, '/show.php')];
		$tool = McpCatalog::compile(['users' => $binding], $imports)['user_show'];
		$this->assertSame(['kind'], $tool['required']);
		$expected = [
			'goal' => ['type' => 'string'],
			'state' => ['type' => 'string', 'enum' => ['on', 'off']],
			'kind' => ['type' => 'string', 'enum' => ['a', 'b']],
			'sort' => ['type' => 'string', 'enum' => ['a', 'b'], 'default' => 'b'],
		];
		$this->assertSame($expected, $tool['properties']);
	}

	public function testOfTwoDeclarationsOfOneNameTheLastCounts(): void {
		$binding = ['file' => '/show.php', 'action' => 'user/show', 'summary' => '', 'method' => '', 'params' => []];
		$needed = ['name' => 'limit', 'type' => 'int', 'default' => null];
		$optional = ['default' => '10'] + $needed;
		$required = static fn(array $params): array => McpCatalog::compile(['users' => $binding], ['/show.php' => $params])['user_show']['required'];
		$this->assertSame([[], ['limit']], [$required([$needed, $optional]), $required([$optional, $needed])]);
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
