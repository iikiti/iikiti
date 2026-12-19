<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

/**
 * Computes subscription billing period transitions without losing access on overdue recoveries.
 */
final class SubscriptionPeriodCalculator
{
	public function addInterval(\DateTimeImmutable $base, string $unit, int $count): \DateTimeImmutable
	{
		$safeCount = max(1, $count);
		$normalizedUnit = strtolower(trim($unit));

		$spec = match ($normalizedUnit) {
			'day' => sprintf('P%dD', $safeCount),
			'week' => sprintf('P%dW', $safeCount),
			'year' => sprintf('P%dY', $safeCount),
			default => sprintf('P%dM', $safeCount),
		};

		return $base->add(new \DateInterval($spec));
	}

	/**
	 * Advances the billing period from the previous anchor until the new period end is strictly
	 * in the future, preventing immediate revocation or re-charge after long grace windows.
	 *
	 * @return array{start: \DateTimeImmutable, end: \DateTimeImmutable}
	 */
	public function advancePastNow(
		\DateTimeImmutable $previousEnd,
		string $unit,
		int $count,
		\DateTimeImmutable $now,
	): array {
		$start = $previousEnd;
		$end = $this->addInterval($start, $unit, $count);

		$guard = 0;
		while ($end <= $now && $guard < 120) {
			$start = $end;
			$end = $this->addInterval($start, $unit, $count);
			++$guard;
		}

		if ($end <= $now) {
			$start = $now;
			$end = $this->addInterval($now, $unit, $count);
		}

		return ['start' => $start, 'end' => $end];
	}
}
