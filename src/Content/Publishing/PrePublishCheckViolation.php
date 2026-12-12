<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

/**
 * Single finding returned by a {@see PrePublishCheckInterface} implementation.
 */
final readonly class PrePublishCheckViolation
{
	public const SEVERITY_ERROR = 'error';
	public const SEVERITY_WARNING = 'warning';

	public function __construct(
		public string $code,
		public string $severity,
		public string $message,
		public ?string $blockId = null,
		public ?string $criterion = null,
	) {
	}

	public function isBlocking(): bool
	{
		return self::SEVERITY_ERROR === $this->severity;
	}

	/**
	 * @return array{code: string, severity: string, message: string, blockId: ?string, criterion: ?string}
	 */
	public function toArray(): array
	{
		return [
			'code' => $this->code,
			'severity' => $this->severity,
			'message' => $this->message,
			'blockId' => $this->blockId,
			'criterion' => $this->criterion,
		];
	}
}
