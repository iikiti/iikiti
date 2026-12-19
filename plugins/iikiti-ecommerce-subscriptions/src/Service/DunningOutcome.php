<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

/**
 * Immutable outcome returned by SubscriptionDunningService operations.
 */
final readonly class DunningOutcome
{
	public function __construct(
		public string $action,
		public string $state,
		public string $dunningStatus,
		public int $attemptCount,
		public ?int $attemptId = null,
		public ?\DateTimeImmutable $nextRetryAt = null,
		public ?\DateTimeImmutable $gracePeriodEndsAt = null,
		public ?string $emailSenderKey = null,
		public ?string $message = null,
	) {
	}
}
