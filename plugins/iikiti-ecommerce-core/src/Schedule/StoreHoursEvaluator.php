<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Schedule;

use iikiti\CMS\Profiler\ProfilerTimer;

/**
 * Deterministic, timezone-aware open/close hours, closure rule, and holiday evaluator.
 */
final class StoreHoursEvaluator
{
	private const MAX_LOOKAHEAD_DAYS = 366;
	private const MAX_WINDOW_SPAN_DAYS = 90;

	public function __construct(
		private readonly ?ProfilerTimer $profilerTimer = null,
	) {
	}

	public function evaluate(StoreScheduleDefinition $schedule, ?\DateTimeImmutable $at = null): ScheduleEvaluationResult
	{
		$work = function () use ($schedule, $at): ScheduleEvaluationResult {
			$tz = $this->resolveTimezone($schedule->timezone);
			$localNow = ($at ?? new \DateTimeImmutable('now', $tz))->setTimezone($tz);
			$localDate = new \DateTimeImmutable($localNow->format('Y-m-d').' 00:00:00', $tz);

			$dayPlan = $this->resolveDayIntervals($schedule, $localDate);
			$todayWindows = $this->projectIntervalsToDate($localDate, $dayPlan['intervals'], $tz);

			foreach ($todayWindows as $window) {
				if ($window->contains($localNow)) {
					return new ScheduleEvaluationResult(
						isOpen: true,
						reason: 'open',
						activeRuleLabel: $dayPlan['holidayLabel'],
						currentWindowEnd: $window->end,
						nextOpenAt: null,
						nextCloseAt: $window->end,
						timezone: $tz->getName(),
						todayWindows: $todayWindows,
					);
				}
			}

			$reason = $this->resolveClosedReason($schedule, $localDate, $localNow, $dayPlan);
			$nextOpenAt = $this->findNextOpenAt($schedule, $localDate, $localNow, $tz, $todayWindows);

			return new ScheduleEvaluationResult(
				isOpen: false,
				reason: $reason['reason'],
				activeRuleLabel: $reason['label'],
				currentWindowEnd: null,
				nextOpenAt: $nextOpenAt,
				nextCloseAt: null,
				timezone: $tz->getName(),
				todayWindows: $todayWindows,
			);
		};

		if (null !== $this->profilerTimer) {
			return $this->profilerTimer->measure('iikiti.ecommerce.schedule_evaluate', $work, 'ecommerce');
		}

		return $work();
	}

	/**
	 * @return list<TimeWindow>
	 */
	public function listOpenWindows(
		StoreScheduleDefinition $schedule,
		\DateTimeImmutable $from,
		\DateTimeImmutable $to,
	): array {
		if ($to <= $from) {
			return [];
		}

		$tz = $this->resolveTimezone($schedule->timezone);
		$localFrom = $from->setTimezone($tz);
		$localTo = $to->setTimezone($tz);

		$maxTo = $localFrom->modify(sprintf('+%d days', self::MAX_WINDOW_SPAN_DAYS));
		if ($localTo > $maxTo) {
			$localTo = $maxTo;
		}

		$cursor = new \DateTimeImmutable($localFrom->format('Y-m-d').' 00:00:00', $tz);
		$endDate = new \DateTimeImmutable($localTo->format('Y-m-d').' 00:00:00', $tz);
		$windows = [];

		while ($cursor <= $endDate) {
			$plan = $this->resolveDayIntervals($schedule, $cursor);
			foreach ($this->projectIntervalsToDate($cursor, $plan['intervals'], $tz) as $window) {
				if ($window->end <= $localFrom || $window->start >= $localTo) {
					continue;
				}
				$clippedStart = $window->start < $localFrom ? $localFrom : $window->start;
				$clippedEnd = $window->end > $localTo ? $localTo : $window->end;
				if ($clippedEnd > $clippedStart) {
					$windows[] = new TimeWindow($clippedStart, $clippedEnd);
				}
			}
			$cursor = $cursor->modify('+1 day');
		}

		return $windows;
	}

	/**
	 * Generates pickup slots within open windows, deduplicating UTC timestamps across DST fall-back.
	 *
	 * @return list<TimeWindow>
	 */
	public function generateSlots(
		StoreScheduleDefinition $schedule,
		\DateTimeImmutable $earliest,
		\DateTimeImmutable $until,
		int $slotDurationMinutes,
	): array {
		if ($slotDurationMinutes <= 0 || $until <= $earliest) {
			return [];
		}

		$tz = $this->resolveTimezone($schedule->timezone);
		$localEarliest = $earliest->setTimezone($tz);
		$localUntil = $until->setTimezone($tz);
		$maxUntil = $localEarliest->modify(sprintf('+%d days', self::MAX_WINDOW_SPAN_DAYS));
		if ($localUntil > $maxUntil) {
			$localUntil = $maxUntil;
		}

		$cursor = new \DateTimeImmutable($localEarliest->format('Y-m-d').' 00:00:00', $tz);
		$endDate = new \DateTimeImmutable($localUntil->format('Y-m-d').' 00:00:00', $tz);
		$slotSeconds = $slotDurationMinutes * 60;
		$earliestTs = $localEarliest->getTimestamp();
		$untilTs = $localUntil->getTimestamp();
		$seen = [];
		$slots = [];

		// Step from unclipped open-window starts so slot boundaries are identical for all callers.
		while ($cursor <= $endDate) {
			$plan = $this->resolveDayIntervals($schedule, $cursor);
			foreach ($this->projectIntervalsToDate($cursor, $plan['intervals'], $tz) as $window) {
				$cursorTs = $window->start->getTimestamp();
				$windowEndTs = $window->end->getTimestamp();

				while (($cursorTs + $slotSeconds) <= $windowEndTs) {
					$slotEndTs = $cursorTs + $slotSeconds;
					if ($cursorTs >= $earliestTs && $slotEndTs <= $untilTs) {
						$key = $cursorTs.':'.$slotEndTs;
						if (!isset($seen[$key])) {
							$seen[$key] = true;
							$slotStart = new \DateTimeImmutable('@'.$cursorTs)->setTimezone($tz);
							$slotEnd = new \DateTimeImmutable('@'.$slotEndTs)->setTimezone($tz);
							if ($slotEnd > $slotStart) {
								$slots[] = new TimeWindow($slotStart, $slotEnd);
							}
						}
					}
					$cursorTs = $slotEndTs;
				}
			}
			$cursor = $cursor->modify('+1 day');
		}

		return $slots;
	}

	/**
	 * @return array{intervals: list<array{0: int, 1: int}>, holidayLabel: ?string, holidayClosed: bool, matchedClosures: list<array{label: string, start: int, end: int}>}
	 */
	private function resolveDayIntervals(StoreScheduleDefinition $schedule, \DateTimeImmutable $localDate): array
	{
		$weekday = strtolower($localDate->format('l'));
		$baseIntervals = [];
		$holidayLabel = null;
		$holidayClosed = false;

		$matchedHoliday = null;
		foreach ($schedule->holidays as $holiday) {
			if ($holiday->matchesDate($localDate)) {
				$matchedHoliday = $holiday;
				break;
			}
		}

		if (null !== $matchedHoliday) {
			$holidayLabel = $matchedHoliday->name;
			if (ScheduleHolidayRule::MODE_CLOSED === $matchedHoliday->mode) {
				$holidayClosed = true;
				$baseIntervals = [];
			} else {
				foreach ($matchedHoliday->hours as $w) {
					$start = StoreScheduleValidator::timeToMinutes($w['open']);
					$end = StoreScheduleValidator::timeToMinutes($w['close']);
					if ($end > $start) {
						$baseIntervals[] = [$start, $end];
					}
				}
			}
		} else {
			foreach ($schedule->weeklyHours[$weekday] ?? [] as $w) {
				$start = StoreScheduleValidator::timeToMinutes($w['open']);
				$end = StoreScheduleValidator::timeToMinutes($w['close']);
				if ($end > $start) {
					$baseIntervals[] = [$start, $end];
				}
			}
		}

		$intervals = $this->normalizeIntervals($baseIntervals);
		$matchedClosures = [];

		foreach ($schedule->closureRules as $rule) {
			if (!$rule->matchesDate($localDate)) {
				continue;
			}
			$sub = $this->closureSubtractionRange($rule);
			if (null === $sub) {
				continue;
			}
			$matchedClosures[] = [
				'label' => '' !== $rule->label ? $rule->label : $rule->id,
				'start' => $sub[0],
				'end' => $sub[1],
			];
			$intervals = $this->subtractInterval($intervals, $sub[0], $sub[1]);
		}

		return [
			'intervals' => $intervals,
			'holidayLabel' => $holidayLabel,
			'holidayClosed' => $holidayClosed,
			'matchedClosures' => $matchedClosures,
		];
	}

	/**
	 * @return array{0: int, 1: int}|null
	 */
	private function closureSubtractionRange(ScheduleClosureRule $rule): ?array
	{
		return match ($rule->timeMode) {
			ScheduleClosureRule::TIME_ALL_DAY => [0, 1440],
			ScheduleClosureRule::TIME_BEFORE => null !== $rule->endTime ?
				[0, StoreScheduleValidator::timeToMinutes($rule->endTime)] :
				null,
			ScheduleClosureRule::TIME_AFTER => null !== $rule->startTime ?
				[StoreScheduleValidator::timeToMinutes($rule->startTime), 1440] :
				null,
			ScheduleClosureRule::TIME_BETWEEN => (null !== $rule->startTime && null !== $rule->endTime) ?
				[StoreScheduleValidator::timeToMinutes($rule->startTime), StoreScheduleValidator::timeToMinutes($rule->endTime)] :
				null,
			default => null,
		};
	}

	/**
	 * @param list<array{0: int, 1: int}> $intervals
	 *
	 * @return list<array{0: int, 1: int}>
	 */
	private function normalizeIntervals(array $intervals): array
	{
		if ([] === $intervals) {
			return [];
		}

		usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		$merged = [$intervals[0]];

		for ($i = 1, $n = count($intervals); $i < $n; ++$i) {
			$lastIdx = count($merged) - 1;
			if ($intervals[$i][0] <= $merged[$lastIdx][1]) {
				$merged[$lastIdx][1] = max($merged[$lastIdx][1], $intervals[$i][1]);
			} else {
				$merged[] = $intervals[$i];
			}
		}

		return $merged;
	}

	/**
	 * @param list<array{0: int, 1: int}> $intervals
	 *
	 * @return list<array{0: int, 1: int}>
	 */
	private function subtractInterval(array $intervals, int $cutStart, int $cutEnd): array
	{
		if ($cutEnd <= $cutStart || [] === $intervals) {
			return $intervals;
		}

		$result = [];
		foreach ($intervals as [$start, $end]) {
			if ($cutEnd <= $start || $cutStart >= $end) {
				$result[] = [$start, $end];
				continue;
			}
			if ($cutStart > $start) {
				$result[] = [$start, $cutStart];
			}
			if ($cutEnd < $end) {
				$result[] = [$cutEnd, $end];
			}
		}

		return $result;
	}

	/**
	 * @param list<array{0: int, 1: int}> $intervals
	 *
	 * @return list<TimeWindow>
	 */
	private function projectIntervalsToDate(
		\DateTimeImmutable $localDate,
		array $intervals,
		\DateTimeZone $tz,
	): array {
		$windows = [];
		$dateStr = $localDate->format('Y-m-d');

		foreach ($intervals as [$startMin, $endMin]) {
			$startDt = $this->minuteOfDayToDateTime($dateStr, $startMin, $tz);
			$endDt = $this->minuteOfDayToDateTime($dateStr, $endMin, $tz);
			if ($endDt > $startDt) {
				$windows[] = new TimeWindow($startDt, $endDt);
			}
		}

		return $windows;
	}

	private function minuteOfDayToDateTime(string $dateStr, int $minutes, \DateTimeZone $tz): \DateTimeImmutable
	{
		if ($minutes >= 1440) {
			return new \DateTimeImmutable($dateStr.' 00:00:00', $tz)->modify('+1 day');
		}
		$hours = intdiv($minutes, 60);
		$mins = $minutes % 60;

		return new \DateTimeImmutable(sprintf('%s %02d:%02d:00', $dateStr, $hours, $mins), $tz);
	}

	/**
	 * @param array{intervals: list<array{0: int, 1: int}>, holidayLabel: ?string, holidayClosed: bool, matchedClosures: list<array{label: string, start: int, end: int}>} $dayPlan
	 *
	 * @return array{reason: string, label: ?string}
	 */
	private function resolveClosedReason(
		StoreScheduleDefinition $schedule,
		\DateTimeImmutable $localDate,
		\DateTimeImmutable $localNow,
		array $dayPlan,
	): array {
		$nowMin = ((int) $localNow->format('G') * 60) + (int) $localNow->format('i');

		foreach ($dayPlan['matchedClosures'] as $closure) {
			if ($nowMin >= $closure['start'] && $nowMin < $closure['end']) {
				return ['reason' => 'closure_rule', 'label' => $closure['label']];
			}
		}

		if ($dayPlan['holidayClosed']) {
			return ['reason' => 'holiday', 'label' => $dayPlan['holidayLabel']];
		}

		if (null !== $dayPlan['holidayLabel']) {
			return ['reason' => 'outside_holiday_hours', 'label' => $dayPlan['holidayLabel']];
		}

		return ['reason' => 'outside_hours', 'label' => null];
	}

	/**
	 * @param list<TimeWindow> $todayWindows
	 */
	private function findNextOpenAt(
		StoreScheduleDefinition $schedule,
		\DateTimeImmutable $localDate,
		\DateTimeImmutable $localNow,
		\DateTimeZone $tz,
		array $todayWindows,
	): ?\DateTimeImmutable {
		foreach ($todayWindows as $window) {
			if ($window->start > $localNow) {
				return $window->start;
			}
		}

		for ($offset = 1; $offset <= self::MAX_LOOKAHEAD_DAYS; ++$offset) {
			$candidateDate = $localDate->modify(sprintf('+%d days', $offset));
			$plan = $this->resolveDayIntervals($schedule, $candidateDate);
			$windows = $this->projectIntervalsToDate($candidateDate, $plan['intervals'], $tz);
			if ([] !== $windows) {
				return $windows[0]->start;
			}
		}

		return null;
	}

	private function resolveTimezone(string $timezone): \DateTimeZone
	{
		try {
			return new \DateTimeZone('' !== $timezone ? $timezone : 'UTC');
		} catch (\Throwable) {
			return new \DateTimeZone('UTC');
		}
	}
}
