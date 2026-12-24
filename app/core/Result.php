<?php declare(strict_types=1);

/**
 * Lightweight Rust-style Result wrapper. `T` is the success payload — covariant
 * so a `Result<Specific>` flows naturally into a caller declaring `Result<Wider>`
 * (e.g. composing `Result<User>` into a method that returns `Result<mixed>`).
 * The class is final, mutation-free past construction, and only ever exposes
 * `T` via read accessors (`->res`, `unwrap()`, `unwrapOr()`), so covariance is
 * sound here — there is no consumer position that would observe `T`.
 *
 * @template-covariant T
 */
final readonly class Result {
	/**
	 * @param ?string $err
	 * @param T $res
	 */
	public function __construct(public ?string $err, public mixed $res) {
	}

	/**
	 * Static factories can't reference the class template `T` (it's bound per
	 * instance, not at the class), so this declares its own method template and
	 * infers the payload type straight from `$res` — `Result::ok($user)` yields
	 * `Result<User>`, not `Result<mixed>`.
	 * @template TValue
	 * @param TValue $res
	 * @return self<TValue>
	 */
	#[\NoDiscard]
	public static function ok(mixed $res): self {
		return new self(null, $res);
	}

	/**
	 * A failed result carries no success value, so its payload type is the
	 * bottom type `never` — which, with the covariant template, lets it flow
	 * into any `Result<X>` slot. `$res` is optional error *context*, not a
	 * success payload. The constructor binds `T` to the `mixed` context value,
	 * so the `never` narrowing is asserted here rather than inferred.
	 *
	 * Pass a plain `e_` key or append one `:code` for a 4xx or 5xx status
	 * supported by Response::status().
	 * The suffix immediately sets the current HTTP status and is removed from
	 * the stored key.
	 * @return self<never>
	 */
	#[\NoDiscard]
	public static function err(string $err, mixed $res = null): self {
		$pos = strpos($err, ':');
		if ($pos !== false) {
			Response::current()->status((int)substr($err, $pos + 1));
			$err = substr($err, 0, $pos);
		}
		/** @phpstan-ignore-next-line err() narrows the payload to never; see above */
		return new self($err, $res);
	}

	/**
	 * Return the success value or throw a refusal that retains the original result.
	 *
	 * @return T The success payload.
	 * @throws ResultError If the result has a truthy error key.
	 */
	public function unwrap(): mixed {
		if ($this->err) {
			$message = $this->err;
			// Keep diagnostic text free of user serializers and recursive structures.
			$context = $this->res;
			$diagnostic = is_array($context) ? array_all(
				$context,
				static fn(mixed $value): bool => $value === null || is_scalar($value),
			) : is_scalar($context);
			if ($context && $diagnostic) {
				$message .= ': ' . json_encode(
					$context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE
				);
			}
			throw ResultError::fromResult($message, $this);
		}

		return $this->res;
	}

	/**
	 * In case of error return default value. `$default` gets its own template so
	 * the covariant `T` never lands in a parameter (contravariant) position, and
	 * the caller gets the precise `T|TDefault` union back.
	 * @template TDefault
	 * @param TDefault $default
	 * @return T|TDefault
	 */
	#[\NoDiscard]
	public function unwrapOr(mixed $default): mixed {
		if ($this->err) {
			return $default;
		}

		return $this->res;
	}


	/**
	 * The function combines two or multiple results and return ok if all ok
	 * or first error from first result that failed
	 * @template TValue
	 * @param Result<TValue> ...$Results
	 * @return array<TValue>
	 */
	public static function unwrapAll(Result ...$Results): array {
		return array_map(fn($Result) => $Result->unwrap(), $Results);
	}

	/**
	 * @return array{?string,T}
	 */
	public function toArray(): array {
		return [$this->err, $this->res];
	}
}
