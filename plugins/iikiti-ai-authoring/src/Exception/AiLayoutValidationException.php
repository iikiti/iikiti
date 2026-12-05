<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Exception;

final class AiLayoutValidationException extends \RuntimeException
{
	/**
	 * @param list<array<string,mixed>> $violations
	 */
	public function __construct(
		string $message,
		public readonly array $violations = [],
		?\Throwable $previous = null,
	) {
		parent::__construct($message, 422, $previous);
	}
}
