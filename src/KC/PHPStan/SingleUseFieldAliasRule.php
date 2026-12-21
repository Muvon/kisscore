<?php declare(strict_types=1);

namespace KC\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/** @implements Rule<FunctionLike> */
final class SingleUseFieldAliasRule implements Rule {
	public function __construct(private readonly ReflectionProvider $reflectionProvider) {
	}

	public function getNodeType(): string {
		return FunctionLike::class;
	}

	public function processNode(Node $node, Scope $scope): array {
		$statements = $node->getStmts();
		if ($statements === null || $node->returnsByRef()) {
			return [];
		}

		$candidates = [];
		foreach ($statements as $index => $statement) {
			$next = $statements[$index + 1] ?? null;
			if (!$statement instanceof Stmt\Expression || !$statement->expr instanceof Expr\Assign || !$next instanceof Stmt\Return_) {
				continue;
			}

			$target = $statement->expr->var;
			$field = $statement->expr->expr;
			$call = $next->expr;
			if (!$target instanceof Expr\Variable || !is_string($target->name)
				|| in_array($target->name, Scope::SUPERGLOBAL_VARIABLES, true)
				|| !$field instanceof Expr\ArrayDimFetch
				|| (!$field->dim instanceof String_ && !$field->dim instanceof Int_)
				|| !$field->var instanceof Expr\Variable || !is_string($field->var->name)
				|| (!$call instanceof Expr\FuncCall && !$call instanceof Expr\StaticCall)
			) {
				continue;
			}

			$args = $call->getRawArgs();
			$arg = $args[0] ?? null;
			if (count($args) !== 1 || !$arg instanceof Arg || $arg->byRef || $arg->unpack || $arg->name !== null
				|| !$arg->value instanceof Expr\Variable || $arg->value->name !== $target->name
			) {
				continue;
			}

			$candidates[$target->name] = [$statement, $call];
		}

		if ($candidates === []) {
			return [];
		}

		// Count all occurrences once, including bindings, writes and closure captures.
		$occurrences = [];
		$uses = (new NodeFinder())->find($node, static fn (Node $part): bool =>
			$part instanceof Expr\Variable || $part instanceof Expr\FuncCall
			|| $part instanceof Expr\Include_ || $part instanceof Expr\Eval_
		);
		foreach ($uses as $use) {
			if ($use instanceof Expr\Variable && is_string($use->name)) {
				$occurrences[$use->name] = ($occurrences[$use->name] ?? 0) + 1;
			} elseif (!$use instanceof Expr\FuncCall
				|| !$use->name instanceof Name
				|| in_array(strtolower($use->name->getLast()), ['compact', 'extract', 'get_defined_vars'], true)
			) {
				// This scope can read or bind locals without an explicit variable node.
				return [];
			}
		}

		$errors = [];
		foreach ($candidates as $name => [$statement, $call]) {
			if ($occurrences[$name] !== 2) {
				continue;
			}

			if ($call instanceof Expr\FuncCall) {
				if (!$call->name instanceof Name || !$this->reflectionProvider->hasFunction($call->name, $scope)) {
					continue;
				}
				$callee = $this->reflectionProvider->getFunction($call->name, $scope);
			} else {
				if (!$call->class instanceof Name || !$call->name instanceof Identifier || strtolower($call->class->toString()) === 'static') {
					continue;
				}
				$className = $scope->resolveName($call->class);
				if (!$this->reflectionProvider->hasClass($className)) {
					continue;
				}
				$class = $this->reflectionProvider->getClass($className);
				$methodName = $call->name->toString();
				if (!$class->hasNativeMethod($methodName)) {
					continue;
				}
				$callee = $class->getNativeMethod($methodName);
				if (!$callee->isStatic() || !$scope->canCallMethod($callee)) {
					continue;
				}
			}

			foreach ($callee->getVariants() as $variant) {
				$parameter = $variant->getParameters()[0] ?? null;
				if ($parameter === null || !$parameter->passedByReference()->no()) {
					continue 2;
				}
			}

			$errors[] = RuleErrorBuilder::message(sprintf('Inline single-use field alias $%s in the return call.', $name))
				->identifier('kisscore.singleUseFieldAlias')
				->line($statement->getStartLine())
				->build();
		}

		return $errors;
	}
}
