<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Computes exact integer minor-unit proration for mid-cycle plan upgrades and downgrades
 * (zero IEEE-754 float casts).
 */
final readonly class SubscriptionProrationService
{
	/**
	 * Returns signed Money adjustment: positive = upgrade charge due now, negative = downgrade credit for next cycle.
	 */
	public function calculateProration(
		Money $oldPlanPrice,
		Money $newPlanPrice,
		\DateTimeImmutable $periodStart,
		\DateTimeImmutable $periodEnd,
		\DateTimeImmutable $changeAt,
	): Money {
		if ($oldPlanPrice->currencyCode !== $newPlanPrice->currencyCode) {
			throw new \InvalidArgumentException('Cannot prorate across different currencies.');
		}

		$totalSeconds = $periodEnd->getTimestamp() - $periodStart->getTimestamp();
		if ($totalSeconds <= 0) {
			return Money::zero($oldPlanPrice->currencyCode);
		}

		$unusedSeconds = max(0, min($totalSeconds, $periodEnd->getTimestamp() - $changeAt->getTimestamp()));
		if (0 === $unusedSeconds) {
			return Money::zero($oldPlanPrice->currencyCode);
		}

		$diff = $newPlanPrice->subtract($oldPlanPrice);
		if ($diff->isZero()) {
			return $diff;
		}

		// Exact integer allocation across [unusedSeconds, usedSeconds] using Money::allocate().
		$usedSeconds = $totalSeconds - $unusedSeconds;
		if (0 === $usedSeconds) {
			return $diff;
		}

		return $diff->allocate([$unusedSeconds, $usedSeconds])[0];
	}
}
