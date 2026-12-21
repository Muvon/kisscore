<?php declare(strict_types=1);

namespace KC\Tests;

use KC\PHPStan\SingleUseFieldAliasRule;
use PHPStan\Testing\RuleTestCase;
use function compact as collectLocals;

/** @extends RuleTestCase<SingleUseFieldAliasRule> */
final class SingleUseFieldAliasRuleTest extends RuleTestCase {
	public static function getAdditionalConfigFiles(): array {
		return [__DIR__ . '/../phpstan-rules.neon'];
	}

	protected function getRule(): SingleUseFieldAliasRule {
		return self::getContainer()->getByType(SingleUseFieldAliasRule::class);
	}

	public function testReportsOnlyUnambiguousSingleUseFieldAliases(): void {
		$this->analyse([__FILE__], [
			['Inline single-use field alias $plan in the return call.', 30],
			['Inline single-use field alias $value in the return call.', 36],
		]);
	}
}

final class SingleUseFieldAliasCases {
	/** @param array{plan: string} $account */
	public static function oneUse(array $account): bool {
		$plan = $account['plan'];
		return self::isPaid($plan);
	}

	/** @param array{string} $fields */
	public static function directFunction(array $fields): int {
		$value = $fields[0];
		return strlen($value);
	}

	/** @param array{plan: string} $account */
	public static function twoUses(array $account): bool {
		$plan = $account['plan'];
		if ($plan === '') {
			return false;
		}
		return self::isPaid($plan);
	}

	/** @param array{plan: string} $account */
	public static function usedInAnotherBranch(array $account, bool $enabled): bool {
		if ($enabled) {
			$plan = 'free';
			return self::isPaid($plan);
		}
		$plan = $account['plan'];
		return self::isPaid($plan);
	}

	/** @param array{plan: string} $account */
	public static function byReference(array $account): int {
		$plan = $account['plan'];
		return self::mutate($plan);
	}

	/** @param array{plan: string} $account */
	public static function previouslyBound(array $account, string &$plan): bool {
		$plan = $account['plan'];
		return self::isPaid($plan);
	}

	/** @param array<string, string> $account */
	public static function dynamicField(array $account, string $key): bool {
		$plan = $account[$key];
		return self::isPaid($plan);
	}

	/** @param array{plan: string} $account */
	public static function complexRead(array $account): bool {
		$plan = trim($account['plan']);
		return self::isPaid($plan);
	}

	/** @param array{plan: string} $account */
	public static function multipleArguments(array $account): bool {
		$plan = $account['plan'];
		return str_contains($plan, 'paid');
	}

	/** @param array{plan: string} $account */
	public static function nonAdjacent(array $account): bool {
		$plan = $account['plan'];
		echo 'checking';
		return self::isPaid($plan);
	}

	/** @param array{plan: string} $account */
	public static function indirectCall(array $account, callable $check): mixed {
		$plan = $account['plan'];
		return $check($plan);
	}

	/** @param array{plan: string} $account */
	public static function instanceCall(array $account, self $checker): bool {
		$plan = $account['plan'];
		return $checker->check($plan);
	}

	/**
	 * @param array{plan: 'plan'} $account
	 * @return array<string, string>
	 */
	public static function readsLocalScope(array $account): array {
		$plan = $account['plan'];
		return collectLocals($plan);
	}

	private static function isPaid(string $plan): bool {
		return $plan === 'paid';
	}

	private static function mutate(string &$plan): int {
		$plan = trim($plan);
		return strlen($plan);
	}

	private function check(string $plan): bool {
		return self::isPaid($plan);
	}
}
