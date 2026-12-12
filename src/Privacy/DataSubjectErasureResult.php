<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

final readonly class DataSubjectErasureResult
{
	/**
	 * @param array<string, mixed> $details Zero-PII counts and operational metadata only
	 */
	public function __construct(
		public string $contributorKey,
		public string $pluginSlug,
		public DataSubjectErasureOutcome $outcome,
		public int $affectedCount = 0,
		public int $retainedCount = 0,
		public ?string $legalHoldReason = null,
		public ?string $blockingReason = null,
		public array $details = [],
	) {
	}

	public static function noData(string $contributorKey, string $pluginSlug): self
	{
		return new self($contributorKey, $pluginSlug, DataSubjectErasureOutcome::NO_DATA);
	}
}
