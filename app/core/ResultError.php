<?php declare(strict_types=1);

final class ResultError extends Error {
	/** @var Result<mixed>|null */
	private ?Result $Result = null;

	/**
	 * Carry a failed result across an exception boundary without losing its payload.
	 *
	 * @param string $message Exception message for callers that do not consume the attached result.
	 * @param Result<mixed> $Result Original result to recover when encoding the action response.
	 */
	public static function fromResult(string $message, Result $Result): self {
		$Error = new self($message);
		$Error->Result = $Result;
		return $Error;
	}

	/**
	 * Recover the action result without parsing the exception message.
	 *
	 * @return Result<mixed>|null Original result, or null for a refusal thrown without one.
	 */
	public function getResult(): ?Result {
		return $this->Result;
	}
}
