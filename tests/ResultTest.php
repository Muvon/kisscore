<?php declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ResultTest extends TestCase {
	protected function tearDown(): void {
		Response::current(true);
	}

	public function testErrHelperSetsResponseStatusAndStripsSuffix(): void {
		$Response = Response::current(true);
		$Result = err('e_error:414');

		$this->assertSame(414, $Response->getStatus());
		$this->assertSame('e_error', $Result->err);
	}

	public function testErrFactorySetsResponseStatusAndKeepsContext(): void {
		$Response = Response::current(true)->status(404);
		$Result = Result::err('e_error_list:409', ['name_taken']);

		$this->assertSame(409, $Response->getStatus());
		$this->assertSame(['e_error_list', ['name_taken']], $Result->toArray());
	}

	public function testErrWithoutStatusSuffixKeepsResponseStatusAndContext(): void {
		$Response = Response::current(true)->status(404);

		$Result = err('e_error', ['name_taken']);

		$this->assertSame(['e_error', ['name_taken']], $Result->toArray());
		$this->assertSame(404, $Response->getStatus());
	}

	public function testOkCarriesValueAndUnwraps(): void {
		$Result = ok(['id' => 1]);
		$this->assertNull($Result->err);
		$this->assertSame(['id' => 1], $Result->res);
		$this->assertSame(['id' => 1], $Result->unwrap());
		$this->assertSame(['id' => 1], $Result->unwrapOr('fallback'));
	}

	public function testErrHasNoValueAndUnwrapThrows(): void {
		$Result = err('e_not_found');
		$this->assertSame('e_not_found', $Result->err);
		$this->assertSame('default', $Result->unwrapOr('default'));

		$this->expectException(ResultError::class);
		$Result->unwrap();
	}

	public function testUnwrapMessageIncludesContext(): void {
		$Result = err('e_bad', ['id' => 7]);
		try {
			$Result->unwrap();
			$this->fail('expected ResultError');
		} catch (ResultError $e) {
			$this->assertStringContainsString('e_bad', $e->getMessage());
			$this->assertStringContainsString('"id":7', $e->getMessage());
			$this->assertSame($Result, $e->getResult());
		}
	}

	/** Verify that diagnostic formatting leaves complex context untouched, even with a recursive array. */
	public function testUnwrapKeepsComplexContextWithoutSerializingIt(): void {
		$Object = new class implements JsonSerializable {
			public function jsonSerialize(): never {
				throw new LogicException('Diagnostic formatting invoked the serializer');
			}
		};
		$recursive = [];
		$recursive['self'] = &$recursive;

		foreach ([$Object, ['object' => $Object], ['nested' => [$Object]], $recursive] as $context) {
			$Result = err('e_bad', $context);
			try {
				$Result->unwrap();
				$this->fail('expected ResultError');
			} catch (ResultError $Error) {
				$this->assertSame('e_bad', $Error->getMessage());
				$this->assertSame($Result, $Error->getResult());
			}
		}
	}

	public function testToArrayShape(): void {
		$this->assertSame([null, 'v'], ok('v')->toArray());
		$this->assertSame(['e_x', null], err('e_x')->toArray());
	}

	public function testUnwrapAll(): void {
		$this->assertSame([1, 2, 3], Result::unwrapAll(ok(1), ok(2), ok(3)));
	}

	public function testUnwrapAllPropagatesFirstError(): void {
		$this->expectException(ResultError::class);
		Result::unwrapAll(ok(1), err('e_mid'), ok(3));
	}

	public function testErrListWrapsErrors(): void {
		$Result = err_list(['field_required', 'name_taken']);
		$this->assertSame('e_error_list', $Result->err);
		$this->assertSame(['field_required', 'name_taken'], $Result->res);
	}
}
