<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Digest;

/**
 * Computes the next UTC digest send timestamp in the recipient's local timezone.
 */
final readonly class NotificationDigestScheduler
{
	public function nextScheduledFor(
		string $cadence,
		int $digestHourLocal,
		int $digestDayOfWeek,
		?\DateTimeZone $timeZone = null,
		?\DateTimeImmutable $now = null,
	): \DateTimeImmutable {
		$tz = $timeZone ?? new \DateTimeZone('UTC');
		$base = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone($tz);
		$hour = max(0, min(23, $digestHourLocal));
		$dayOfWeek = max(1, min(7, $digestDayOfWeek)); // ISO-8601: 1=Mon .. 7=Sun

		$candidate = $base->setTime($hour, 0, 0);

		if ('weekly' === $cadence) {
			$currentIsoDay = (int) $base->format('N');
			$daysAhead = ($dayOfWeek - $currentIsoDay + 7) % 7;
			if (0 === $daysAhead && $candidate <= $base) {
				$daysAhead = 7;
			}
			$candidate = $candidate->modify('+'.$daysAhead.' days');
		} else {
			if ($candidate <= $base) {
				$candidate = $candidate->modify('+1 day');
			}
		}

		return $candidate->setTimezone(new \DateTimeZone('UTC'));
	}
}
