<?php declare(strict_types=1);

namespace KC\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeCombinator;
use Result;

/** @implements Rule<Expr\CallLike> */
final class ErrorKeyRule implements Rule {
	// The error statuses accepted by Response::status(); covered by ErrorKeyRuleTest.
	private const array STATUSES = [
		'400', '401', '402', '403', '404', '405', '406', '407', '408', '409',
		'410', '411', '412', '413', '414', '415', '416', '417', '424', '429',
		'500', '501', '502', '503', '504', '505',
	];

	public function __construct(private readonly ReflectionProvider $reflectionProvider) {
	}

	public function getNodeType(): string {
		return Expr\CallLike::class;
	}

	public function processNode(Node $node, Scope $scope): array {
		if ($node instanceof Expr\FuncCall) {
			if (!$node->name instanceof Name || strcasecmp($node->name->toString(), 'err') !== 0
				|| strcasecmp($this->reflectionProvider->resolveFunctionName($node->name, $scope) ?? '', 'err') !== 0
			) {
				return [];
			}
		} elseif ($node instanceof Expr\StaticCall || $node instanceof Expr\New_) {
			if (!$node->class instanceof Name || strcasecmp($scope->resolveName($node->class), Result::class) !== 0) {
				return [];
			}
			if ($node instanceof Expr\StaticCall && !$this->hasName($node->name, 'err')) {
				return [];
			}
		} else {
			return [];
		}

		if ($node->isFirstClassCallable()) {
			return [];
		}

		$mode = $node instanceof Expr\New_ ? 'constructor' : 'factory';
		foreach ($node->getArgs() as $index => $arg) {
			if ($arg->unpack || ($arg->name === null ? $index !== 0 : $arg->name->toString() !== 'err')) {
				continue;
			}

			if ($this->isInvalid($arg->value, $scope, $mode)) {
				return [RuleErrorBuilder::message(sprintf(
					'Use %s as the error key; put error details in the second argument ($res).',
					$mode === 'constructor' ? 'a plain e_ snake_case key or null' : 'an e_ snake_case key with at most one supported :status suffix',
				))->identifier('kisscore.errorKey')->line($arg->value->getStartLine())->build()];
			}

			return [];
		}

		return [];
	}

	/** @param 'constructor'|'factory' $mode */
	private function isInvalid(Expr $key, Scope $scope, string $mode): bool {
		if (($key instanceof Expr\MethodCall || $key instanceof Expr\NullsafeMethodCall)
			&& $this->hasName($key->name, 'getMessage') && !$key->isFirstClassCallable()
		) {
			return true;
		}

		$keys = TypeCombinator::removeNull($scope->getType($key))->getConstantStrings();
		if ($keys === []) {
			return $key instanceof Expr\BinaryOp\Concat || $key instanceof InterpolatedString;
		}

		foreach ($keys as $constant) {
			$parts = explode(':', $constant->getValue(), 2);
			if (preg_match('/\Ae_[a-z][a-z0-9]*(?:_[a-z0-9]+)*\z/', $parts[0]) !== 1
				|| (isset($parts[1]) && ($mode === 'constructor' || !in_array($parts[1], self::STATUSES, true)))
			) {
				return true;
			}
		}

		return false;
	}

	private function hasName(Expr|Identifier $node, string $name): bool {
		return $node instanceof Identifier && strcasecmp($node->toString(), $name) === 0;
	}
}
