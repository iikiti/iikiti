<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Dto;

final readonly class LinkCheckResult
{
	public function __construct(
		public bool $ok,
		public ?int $httpStatus = null,
		public ?string $failureReason = null,
		public bool $transient = false,
		public ?int $resolvedObjectId = null,
	) {
	}

	public static function ok(?int $httpStatus = 200, ?int $resolvedObjectId = null): self
	{
		return new self(true, $httpStatus, null, false, $resolvedObjectId);
	}

	public static function broken(string $reason, ?int $httpStatus = null, bool $transient = false): self
	{
		return new self(false, $httpStatus, $reason, $transient, null);
	}
}
