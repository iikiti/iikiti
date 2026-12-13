<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Message;

final readonly class RecordExperimentEventMessage
{
	public function __construct(
		public int $siteId,
		public int $experimentId,
		public int $variantId,
		public ?int $goalId,
		public string $bucketDate,
		public string $consentState,
		public string $dedupKey,
		public int $dedupTtlSeconds = 86400,
		public int $revenueMinor = 0,
		public ?string $currencyCode = null,
	) {
	}
}
