<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Schedule;

/**
 * Validates StoreScheduleDefinition payloads and reports human-readable errors.
 */
final class StoreScheduleValidator
{
	private const TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$|^24:00$/';
	private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';
	private const VALID_OCCURRENCES = [1, 2, 3, 4, -1];

	/**
	 * @var array<string, true>|null
	 */
	private static ?array $validTimezones = null;

	/**
	 * @return list<string> validation error messages (empty when valid)
	 */
	public function validate(StoreScheduleDefinition $schedule): array
	{
		$errors = [];

		if (!$this->isValidTimezone($schedule->timezone)) {
			$errors[] = sprintf('Invalid IANA timezone "%s".', $schedule->timezone);
		}

		foreach ($schedule->weeklyHours as $day => $windows) {
			if (!in_array($day, StoreScheduleDefinition::WEEKDAYS, true)) {
				$errors[] = sprintf('Invalid weekday "%s" in weeklyHours.', $day);
				continue;
			}
			$errors = [...$errors, ...$this->validateWindows($windows, sprintf('weeklyHours.%s', $day))];
		}

		foreach ($schedule->closureRules as $index => $rule) {
			$prefix = sprintf('closureRules[%d]', $index);
			if ('' === $rule->id) {
				$errors[] = $prefix.'.id is required.';
			}
			if (mb_strlen($rule->label) > 120) {
				$errors[] = $prefix.'.label must be at most 120 characters.';
			}
			$errors = [...$errors, ...$this->validateClosureRule($rule, $prefix)];
		}

		foreach ($schedule->holidays as $index => $holiday) {
			$prefix = sprintf('holidays[%d]', $index);
			if ('' === $holiday->id) {
				$errors[] = $prefix.'.id is required.';
			}
			if ('' === $holiday->name) {
				$errors[] = $prefix.'.name is required.';
			}
			$errors = [...$errors, ...$this->validateHolidayRule($holiday, $prefix)];
		}

		return $errors;
	}

	public function isValidTimezone(string $timezone): bool
	{
		if (null === self::$validTimezones) {
			self::$validTimezones = array_fill_keys(\DateTimeZone::listIdentifiers(), true);
		}

		return isset(self::$validTimezones[$timezone]);
	}

	/**
	 * @param list<array{open: string, close: string}> $windows
	 *
	 * @return list<string>
	 */
	private function validateWindows(array $windows, string $prefix): array
	{
		$errors = [];
		$ranges = [];

		foreach ($windows as $idx => $window) {
			$open = $window['open'];
			$close = $window['close'];
			if (!$this->isValidTime($open) || !$this->isValidTime($close)) {
				$errors[] = sprintf('%s[%d] times must be HH:MM between 00:00 and 24:00.', $prefix, $idx);
				continue;
			}
			$openMin = self::timeToMinutes($open);
			$closeMin = self::timeToMinutes($close);
			if ($closeMin <= $openMin) {
				$errors[] = sprintf('%s[%d] close time must be strictly after open time.', $prefix, $idx);
				continue;
			}
			$ranges[] = [$openMin, $closeMin];
		}

		usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		for ($i = 1, $n = count($ranges); $i < $n; ++$i) {
			if ($ranges[$i][0] < $ranges[$i - 1][1]) {
				$errors[] = sprintf('%s contains overlapping time windows.', $prefix);
				break;
			}
		}

		return $errors;
	}

	/**
	 * @return list<string>
	 */
	private function validateClosureRule(ScheduleClosureRule $rule, string $prefix): array
	{
		$errors = [];

		switch ($rule->matchType) {
			case ScheduleClosureRule::MATCH_DATE_RANGE:
				if (null === $rule->startDate || !$this->isValidDate($rule->startDate)) {
					$errors[] = $prefix.'.startDate must be a valid YYYY-MM-DD date.';
				}
				if (null === $rule->endDate || !$this->isValidDate($rule->endDate)) {
					$errors[] = $prefix.'.endDate must be a valid YYYY-MM-DD date.';
				}
				if (null !== $rule->startDate && null !== $rule->endDate && $rule->endDate < $rule->startDate) {
					$errors[] = $prefix.'.endDate must be on or after startDate.';
				}
				break;

			case ScheduleClosureRule::MATCH_WEEKDAYS:
				if ([] === $rule->days) {
					$errors[] = $prefix.'.days must contain at least one weekday.';
				}
				foreach ($rule->days as $day) {
					if (!in_array($day, StoreScheduleDefinition::WEEKDAYS, true)) {
						$errors[] = sprintf('%s.days contains invalid weekday "%s".', $prefix, $day);
					}
				}
				$errors = [...$errors, ...$this->validateMonths($rule->months, $prefix)];
				break;

			case ScheduleClosureRule::MATCH_NTH_WEEKDAY_OF_MONTH:
				if (null === $rule->weekday || !in_array($rule->weekday, StoreScheduleDefinition::WEEKDAYS, true)) {
					$errors[] = $prefix.'.weekday must be a valid weekday name.';
				}
				if (null === $rule->occurrence || !in_array($rule->occurrence, self::VALID_OCCURRENCES, true)) {
					$errors[] = $prefix.'.occurrence must be one of 1, 2, 3, 4, or -1.';
				}
				$errors = [...$errors, ...$this->validateMonths($rule->months, $prefix)];
				break;

			case ScheduleClosureRule::MATCH_ISO_WEEKS:
				if ([] === $rule->weeks) {
					$errors[] = $prefix.'.weeks must contain at least one ISO week (1..53).';
				}
				foreach ($rule->weeks as $week) {
					if ($week < 1 || $week > 53) {
						$errors[] = sprintf('%s.weeks contains invalid ISO week %d.', $prefix, $week);
					}
				}
				foreach ($rule->days as $day) {
					if (!in_array($day, StoreScheduleDefinition::WEEKDAYS, true)) {
						$errors[] = sprintf('%s.days contains invalid weekday "%s".', $prefix, $day);
					}
				}
				break;

			case ScheduleClosureRule::MATCH_MONTHS:
				if ([] === $rule->months) {
					$errors[] = $prefix.'.months must contain at least one month (1..12).';
				}
				$errors = [...$errors, ...$this->validateMonths($rule->months, $prefix)];
				break;

			default:
				$errors[] = sprintf('%s.matchType "%s" is invalid.', $prefix, $rule->matchType);
				break;
		}

		switch ($rule->timeMode) {
			case ScheduleClosureRule::TIME_ALL_DAY:
				break;
			case ScheduleClosureRule::TIME_BETWEEN:
				if (null === $rule->startTime || !$this->isValidTime($rule->startTime) || null === $rule->endTime || !$this->isValidTime($rule->endTime)) {
					$errors[] = $prefix.' requires valid startTime and endTime (HH:MM) for timeMode "between".';
				} elseif (self::timeToMinutes($rule->endTime) <= self::timeToMinutes($rule->startTime)) {
					$errors[] = $prefix.'.endTime must be strictly after startTime.';
				}
				break;
			case ScheduleClosureRule::TIME_BEFORE:
				if (null === $rule->endTime || !$this->isValidTime($rule->endTime)) {
					$errors[] = $prefix.'.endTime must be a valid HH:MM time for timeMode "before".';
				}
				break;
			case ScheduleClosureRule::TIME_AFTER:
				if (null === $rule->startTime || !$this->isValidTime($rule->startTime)) {
					$errors[] = $prefix.'.startTime must be a valid HH:MM time for timeMode "after".';
				}
				break;
			default:
				$errors[] = sprintf('%s.timeMode "%s" is invalid.', $prefix, $rule->timeMode);
				break;
		}

		return $errors;
	}

	/**
	 * @return list<string>
	 */
	private function validateHolidayRule(ScheduleHolidayRule $holiday, string $prefix): array
	{
		$errors = [];

		switch ($holiday->recurrence) {
			case ScheduleHolidayRule::RECURRENCE_FIXED_DATE:
				if (null === $holiday->month || $holiday->month < 1 || $holiday->month > 12) {
					$errors[] = $prefix.'.month must be between 1 and 12.';
				}
				if (null === $holiday->day || $holiday->day < 1 || $holiday->day > 31) {
					$errors[] = $prefix.'.day must be between 1 and 31.';
				}
				break;
			case ScheduleHolidayRule::RECURRENCE_FLOATING_NTH_WEEKDAY:
				if (null === $holiday->month || $holiday->month < 1 || $holiday->month > 12) {
					$errors[] = $prefix.'.month must be between 1 and 12.';
				}
				if (null === $holiday->weekday || !in_array($holiday->weekday, StoreScheduleDefinition::WEEKDAYS, true)) {
					$errors[] = $prefix.'.weekday must be a valid weekday name.';
				}
				if (null === $holiday->occurrence || !in_array($holiday->occurrence, self::VALID_OCCURRENCES, true)) {
					$errors[] = $prefix.'.occurrence must be one of 1, 2, 3, 4, or -1.';
				}
				break;
			case ScheduleHolidayRule::RECURRENCE_ONE_OFF:
				if (null === $holiday->date || !$this->isValidDate($holiday->date)) {
					$errors[] = $prefix.'.date must be a valid YYYY-MM-DD date.';
				}
				break;
			default:
				$errors[] = sprintf('%s.recurrence "%s" is invalid.', $prefix, $holiday->recurrence);
				break;
		}

		if (ScheduleHolidayRule::MODE_CLOSED === $holiday->mode) {
			return $errors;
		}

		if (ScheduleHolidayRule::MODE_MODIFIED_HOURS === $holiday->mode) {
			if ([] === $holiday->hours) {
				$errors[] = $prefix.'.hours is required when mode is "modified_hours".';
			} else {
				$errors = [...$errors, ...$this->validateWindows($holiday->hours, $prefix.'.hours')];
			}

			return $errors;
		}

		$errors[] = sprintf('%s.mode "%s" is invalid.', $prefix, $holiday->mode);

		return $errors;
	}

	/**
	 * @param list<int> $months
	 *
	 * @return list<string>
	 */
	private function validateMonths(array $months, string $prefix): array
	{
		$errors = [];
		foreach ($months as $month) {
			if ($month < 1 || $month > 12) {
				$errors[] = sprintf('%s.months contains invalid month %d.', $prefix, $month);
			}
		}

		return $errors;
	}

	private function isValidTime(string $time): bool
	{
		return 1 === preg_match(self::TIME_PATTERN, $time);
	}

	private function isValidDate(string $date): bool
	{
		if (1 !== preg_match(self::DATE_PATTERN, $date)) {
			return false;
		}
		[$y, $m, $d] = array_map('intval', explode('-', $date));

		return checkdate($m, $d, $y);
	}

	public static function timeToMinutes(string $time): int
	{
		if ('24:00' === $time) {
			return 1440;
		}
		[$h, $m] = array_map('intval', explode(':', $time));

		return ($h * 60) + $m;
	}
}
