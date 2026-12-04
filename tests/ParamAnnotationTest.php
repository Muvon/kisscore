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

	public static function invalidDeclarations(): iterable {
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
		ParamAnnotation::parse("<?php\n/**\n * @param $declaration\n */", 'example.php');
	}
}
