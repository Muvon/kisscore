<?php declare(strict_types=1);

namespace KC\Tests {

	use KC\PHPStan\ErrorKeyRule;
	use PHPStan\Testing\RuleTestCase;
	use ReflectionClassConstant;
	use ReflectionProperty;
	use Response;
	use Result as CoreResult;
	use RuntimeException;
	use function err as refuse;

	/** @extends RuleTestCase<ErrorKeyRule> */
	final class ErrorKeyRuleTest extends RuleTestCase {
		public static function getAdditionalConfigFiles(): array {
			return [__DIR__ . '/../phpstan-rules.neon'];
		}

		protected function getRule(): ErrorKeyRule {
			return self::getContainer()->getByType(ErrorKeyRule::class);
		}

		public function testChecksErrorKeysAtResolvedCalls(): void {
			$factory = 'Use an e_ snake_case key with at most one supported :status suffix as the error key; put error details in the second argument ($res).';
			$constructor = 'Use a plain e_ snake_case key or null as the error key; put error details in the second argument ($res).';
			$this->analyse([__FILE__], [
				[$factory, 76],
				[$factory, 89],
				[$factory, 90],
				[$factory, 91],
				[$factory, 92],
				[$factory, 93],
				[$factory, 94],
				[$factory, 95],
				[$factory, 96],
				[$factory, 97],
				[$factory, 98],
				[$factory, 99],
				[$constructor, 100],
				[$constructor, 101],
				[$constructor, 102],
				[$factory, 103],
				[$factory, 104],
				[$factory, 105],
				[$factory, 106],
				[$constructor, 107],
				[$factory, 108],
				[$factory, 110],
				[$factory, 135],
			]);
		}

		public function testStatusesMatchResponse(): void {
			$messages = new ReflectionProperty(Response::class, 'messages');
			$expected = array_map(strval(...), array_filter(
				array_keys($messages->getValue()),
				static fn(int $status): bool => $status >= 400 && $status < 600,
			));
			$statuses = new ReflectionClassConstant(ErrorKeyRule::class, 'STATUSES');
			self::assertSame(array_values($expected), $statuses->getValue());
		}
	}

	final class ErrorKeyCases {
		private const string KEY = 'e_dashboard_reference_missing';

		/** @param CoreResult<mixed> $result */
		public static function forwardingAndStatus(CoreResult $result, bool $condition, RuntimeException $error): void {
			\err(self::KEY);
			err(self::KEY . ':404', ['reference' => 1]);
			refuse(res: 'Additional context', err: 'e_invalid_reference');
			CoreResult::ERR(res: 'Additional context', err: 'e_service_unavailable:503');
			new \Result(res: 12, err: null);
			new CoreResult(err: $condition ? 'e_reference_missing' : null, res: 1);
			\err($condition ? 'e_invalid_reference:422' : 'e_reference_missing:404');
			\err($condition ? 'e_invalid_reference:400' : 'e_reference_missing:404');
			\err('e_failed', $error->getMessage());
			if ($result->err) {
				\err($result->err, $result->res);
			}
			$callable = \err(...);
			$callable('diagnostic text');
			\err(...['err' => 'diagnostic text']);
		}

		/** @param CoreResult<mixed> $result */
		public static function invalid(CoreResult $result, bool $condition, string $table, int $id, ?RuntimeException $error): void {
			\err('');
			err('e_Dashboard_not_found');
			refuse(res: 2, err: 'e_dashboard__not_found');
			\err('e_dashboard_not_found_');
			\err('dashboard_not_found');
			\err('e_failed:200');
			\err('e_failed:0404');
			\err('e_failed:404:more');
			\err('e_failed:404 ');
			\err('e_failed: Unexpected error occurred');
			CoreResult::err(res: null, err: 'e_missing:');
			new \Result(res: null, err: 'e_missing:404');
			new CoreResult('e_missing: description', null);
			new CoreResult($condition ? 'human readable error' : null, null);
			\err($condition ? self::KEY : 'bad key');
			\err(match ($id) { 1 => self::KEY, default => 'e_other:418' });
			\err(self::KEY . ':' . $table . ':' . $id);
			CoreResult::err("e_missing:$id");
			new CoreResult("e_missing: $table", null);
			\err($error?->getMessage());
			if ($error !== null) {
				\err(res: $result->res, err: $error->GETMESSAGE());
			}
		}
	}
}

namespace KC\Tests\ErrorKeyShadow {

	use function err as refuse;

	function err(string $key): void {
	}

	final class Result {
		public function __construct(string $key) {
		}

		public static function err(string $key): void {
		}

		public function unrelated(): void {
			err('diagnostic text');
			self::err('diagnostic text');
			new Result('diagnostic text');
			\Result::ok('diagnostic text');
			refuse('diagnostic text');
		}
	}
}
