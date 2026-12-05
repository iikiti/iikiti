<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Integration;

final readonly class FormIntegrationResult
{
	/**
	 * @param array<string,mixed> $responseMeta
	 */
	public function __construct(
		public bool $success,
		public ?int $statusCode = null,
		public ?string $error = null,
		public bool $retryable = false,
		public array $responseMeta = [],
	) {
	}
}
