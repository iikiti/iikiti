<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

/**
 * Exact 5-step progressive cooldown schedule for automated retries and manual resend:
 * 1 min (60s) -> 5 min (300s) -> 10 min (600s) -> 1 hour (3600s) -> 1 day (86400s).
 * After the 5th retry (6th total attempt) fails, the delivery is permanently failed.
 */
final readonly class DeliveryCooldownPolicy
{
	/** @var list<int> */
	public const SCHEDULE_SECONDS = [60, 300, 600, 3600, 86400];

	public const STATUS_RETRYING = 'retrying';
	public const STATUS_PERMANENTLY_FAILED = 'permanently_failed';

	/**
	 * Returns the next delay in seconds for the given failed attempt number (1-indexed),
	 * or null when retries are exhausted (permanent failure).
	 */
	public function nextDelaySeconds(int $failedAttemptNumber): ?int
	{
		$idx = $failedAttemptNumber - 1;
		if ($idx < 0) {
			return self::SCHEDULE_SECONDS[0];
		}

		return self::SCHEDULE_SECONDS[$idx] ?? null;
	}

	public function isPermanentFailure(int $failedAttemptNumber): bool
	{
		return null === $this->nextDelaySeconds($failedAttemptNumber);
	}

	public function remainingCooldownSeconds(?\DateTimeImmutable $cooldownUntil, ?\DateTimeImmutable $now = null): int
	{
		if (null === $cooldownUntil) {
			return 0;
		}
		$clock = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$diff = $cooldownUntil->getTimestamp() - $clock->getTimestamp();

		return max(0, $diff);
	}
}
