<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParamAnnotationTest extends TestCase {
	public function testEscapedStringAndDescriptionStaySeparate(): void {
		$source = <<<'SOURCE'
<?php
/**
 * @var $title="Say \"hello\" to $name" Text with = and "quotes"
 * @param $alias='It\'s fine' Alternate label
 * @var string $format json
 */
SOURCE;
		[$title, $alias, $format] = ParamAnnotation::parse($source, 'example.php');
		$this->assertSame('Say "hello" to $name', $title['default']);
		$this->assertSame('Text with = and "quotes"', $title['description']);
		$this->assertSame("It's fine", $alias['default']);
		// The old whitespace-default syntax is now a description, not an assignment.
		$this->assertNull($format['default']);
		$this->assertSame('json', $format['description']);
	}

	public function testTypeThatTakesNullIsMarked(): void {
		$source = <<<'SOURCE'
<?php
/**
 * @var ?string $goal What for
 * @var ?int $limit
 * @var string $name
 * @var ?array<string,?int> $map
 */
SOURCE;
		$params = ParamAnnotation::parse($source, 'example.php');
		$goal = ['name' => 'goal', 'type' => 'string', 'default' => null];
		$this->assertSame($goal + ['description' => 'What for', 'nullable' => true], $params[0]);
		$this->assertSame(['string', 'int', 'string', 'array'], array_column($params, 'type'));
		$nullable = array_filter($params, static fn(array $param): bool => isset($param['nullable']));
		$this->assertSame(['goal', 'limit', 'map'], array_column($nullable, 'name'));
	}

	public function testListedValuesAreKept(): void {
		$source = <<<'SOURCE'
<?php
/**
 * @var 'on'|'off' $state State
 * @var 'a b'|''|null $kind
 * @var 'one' $only='one'
 */
SOURCE;
		[$state, $kind, $only] = ParamAnnotation::parse($source, 'example.php');
		$this->assertSame(['State', ['on', 'off'], null], [$state['description'], $state['enum'], $state['default']]);
		$this->assertArrayNotHasKey('nullable', $state);
		$this->assertSame([['a b', ''], true], [$kind['enum'] ?? null, $kind['nullable'] ?? null]);
		$this->assertSame([['one'], 'one'], [$only['enum'] ?? null, $only['default']]);
	}

	public function testParamOfAHelperIsNoImportWhenItsTypeSaysMoreThanAName(): void {
		$source = <<<'SOURCE'
<?php
/**
 * @var int $limit=10
 */
/**
 * @param ?int $limit
 * @param ?string $note = null
 * @param 'a'|'b' $kind
 * @param ?DateTime $at
 * @param int $page
 */
SOURCE;
		$params = ParamAnnotation::parse($source, 'example.php');
		$this->assertSame([['limit', '10'], ['page', null]], array_map(static fn(array $p): array => [$p['name'], $p['default']], $params));
	}

	public static function invalidDeclarations(): iterable {
		yield 'default outside the list' => ["'on'|'off' \$state='maybe'"];
		yield 'number for a listed text' => ["'1'|'2' \$state=1"];
		yield 'null type with a default' => ['?int $limit=10'];
		yield 'null in a list with a default' => ["'on'|null \$state='on'"];
		yield ['int $id='];
		yield ['$title="not closed'];
		yield ['$value=someFunction()'];
		yield ['int $id="ten"'];
		yield ['$value Description but no type'];
		yield ['$id=10noSeparator'];
	}

	#[DataProvider('invalidDeclarations')]
	public function testInvalidDefaultFailsCompilation(string $declaration): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('example.php: $');
		ParamAnnotation::parse("<?php\n/**\n * @var $declaration\n */", 'example.php');
	}
}
