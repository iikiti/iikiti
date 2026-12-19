<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

/**
 * Computes smart retry timestamps with deterministic jitter, optional UTC weekend
 * shifting, UTC quiet-hours avoidance, and strict grace_period_ends_at upper bound.
 */
final class SmartRetryScheduler
{
	private const int MAX_JITTER_MINUTES = 180;

	public function computeNextRetryAt(
		DunningScheduleData $schedule,
		\DateTimeImmutable $dunningStartedAt,
		\DateTimeImmutable $gracePeriodEndsAt,
		int $subscriptionId,
		int $nextStepNumber,
		\DateTimeImmutable $now,
		string $declineType = DeclineClassifier::SOFT,
	): ?\DateTimeImmutable {
		$step = $schedule->getStep($nextStepNumber);
		if (null === $step) {
			return null;
		}

		$candidate = $dunningStartedAt->setTimezone(new \DateTimeZone('UTC'))->
			modify(sprintf('+%d hours', $step['delayHours']));

		// Deterministic per-subscription/step jitter prevents thundering-herd gateway bursts.
		$hash = crc32(sprintf('%d:%d', $subscriptionId, $nextStepNumber));
		$jitterMinutes = $hash % (self::MAX_JITTER_MINUTES + 1);
		if ($jitterMinutes > 0) {
			$candidate = $candidate->modify(sprintf('+%d minutes', $jitterMinutes));
		}

		if ($candidate < $now) {
			$candidate = $now->setTimezone(new \DateTimeZone('UTC'))->modify(sprintf('+%d minutes', 5 + ($jitterMinutes % 30)));
		}

		if ($schedule->smartRetryEnabled) {
			if (DeclineClassifier::SOFT === $declineType) {
				$candidate = $this->shiftWeekendToMondayUtc($candidate);
			}
			$candidate = $this->avoidQuietHoursUtc($candidate, $schedule->quietHoursStart, $schedule->quietHoursEnd);
		}

		$graceUtc = $gracePeriodEndsAt->setTimezone(new \DateTimeZone('UTC'));
		if ($candidate > $graceUtc) {
			return null;
		}

		return $candidate;
	}

	private function shiftWeekendToMondayUtc(\DateTimeImmutable $dt): \DateTimeImmutable
	{
		$isoDay = (int) $dt->format('N'); // 6 = Saturday, 7 = Sunday
		if (6 === $isoDay) {
			return $dt->modify('+2 days')->setTime(14, (int) $dt->format('i'));
		}
		if (7 === $isoDay) {
			return $dt->modify('+1 day')->setTime(14, (int) $dt->format('i'));
		}

		return $dt;
	}

	private function avoidQuietHoursUtc(\DateTimeImmutable $dt, ?int $startHour, ?int $endHour): \DateTimeImmutable
	{
		if (null === $startHour || null === $endHour || $startHour === $endHour) {
			return $dt;
		}

		$hour = (int) $dt->format('G');
		$inQuiet = $startHour < $endHour ?
			($hour >= $startHour && $hour < $endHour) :
			($hour >= $startHour || $hour < $endHour);

		if (!$inQuiet) {
			return $dt;
		}

		$target = $dt->setTime($endHour, (int) $dt->format('i'));
		if ($target <= $dt) {
			$target = $target->modify('+1 day');
		}

		return $target;
	}
}
