<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Thrown when one or more server-side {@see PrePublishCheckInterface} checks
 * report blocking (`error`-severity) violations.
 */
final class PrePublishCheckBlockedException extends UnprocessableEntityHttpException
{
	/**
	 * @param list<PrePublishCheckViolation> $violations
	 */
	public function __construct(
		private readonly array $violations,
		string $message = 'Publishing blocked by pre-publish checks.',
	) {
		parent::__construct($message);
	}

	/**
	 * @return list<PrePublishCheckViolation>
	 */
	public function getViolations(): array
	{
		return $this->violations;
	}

	/**
	 * @return list<array{code: string, severity: string, message: string, blockId: ?string, criterion: ?string}>
	 */
	public function getViolationsAsArray(): array
	{
		return array_map(static fn (PrePublishCheckViolation $v): array => $v->toArray(), $this->violations);
	}
}
