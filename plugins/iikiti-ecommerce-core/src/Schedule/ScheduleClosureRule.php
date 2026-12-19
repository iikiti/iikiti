<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Schedule;

/**
 * Custom closure rule subtracting minutes from a local calendar day's open windows.
 */
final readonly class ScheduleClosureRule
{
	public const MATCH_DATE_RANGE = 'date_range';
	public const MATCH_WEEKDAYS = 'weekdays';
	public const MATCH_NTH_WEEKDAY_OF_MONTH = 'nth_weekday_of_month';
	public const MATCH_ISO_WEEKS = 'iso_weeks';
	public const MATCH_MONTHS = 'months';

	public const TIME_ALL_DAY = 'all_day';
	public const TIME_BETWEEN = 'between';
	public const TIME_BEFORE = 'before';
	public const TIME_AFTER = 'after';

	/**
	 * @param list<string> $days   Lowercase weekday names ('monday'..'sunday')
	 * @param list<int>    $months 1..12
	 * @param list<int>    $weeks  ISO week numbers 1..53
	 */
	public function __construct(
		public string $id,
		public string $label,
		public bool $enabled,
		public string $matchType,
		public string $timeMode,
		public ?string $startDate = null,
		public ?string $endDate = null,
		public array $days = [],
		public ?string $weekday = null,
		public ?int $occurrence = null,
		public array $weeks = [],
		public array $months = [],
		public ?string $startTime = null,
		public ?string $endTime = null,
	) {
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$days = [];
		if (isset($data['days']) && is_array($data['days'])) {
			foreach ($data['days'] as $day) {
				if (is_string($day)) {
					$days[] = strtolower(trim($day));
				}
			}
		}

		$months = [];
		if (isset($data['months']) && is_array($data['months'])) {
			foreach ($data['months'] as $month) {
				if (is_int($month)) {
					$months[] = $month;
				}
			}
		}

		$weeks = [];
		if (isset($data['weeks']) && is_array($data['weeks'])) {
			foreach ($data['weeks'] as $week) {
				if (is_int($week)) {
					$weeks[] = $week;
				}
			}
		}

		return new self(
			id: isset($data['id']) && is_string($data['id']) ? trim($data['id']) : '',
			label: isset($data['label']) && is_string($data['label']) ? trim($data['label']) : '',
			enabled: isset($data['enabled']) ? (bool) $data['enabled'] : true,
			matchType: isset($data['matchType']) && is_string($data['matchType']) ? trim($data['matchType']) : '',
			timeMode: isset($data['timeMode']) && is_string($data['timeMode']) ? trim($data['timeMode']) : self::TIME_ALL_DAY,
			startDate: isset($data['startDate']) && is_string($data['startDate']) ? trim($data['startDate']) : null,
			endDate: isset($data['endDate']) && is_string($data['endDate']) ? trim($data['endDate']) : null,
			days: $days,
			weekday: isset($data['weekday']) && is_string($data['weekday']) ? strtolower(trim($data['weekday'])) : null,
			occurrence: isset($data['occurrence']) && is_int($data['occurrence']) ? $data['occurrence'] : null,
			weeks: $weeks,
			months: $months,
			startTime: isset($data['startTime']) && is_string($data['startTime']) ? trim($data['startTime']) : null,
			endTime: isset($data['endTime']) && is_string($data['endTime']) ? trim($data['endTime']) : null,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'label' => $this->label,
			'enabled' => $this->enabled,
			'matchType' => $this->matchType,
			'timeMode' => $this->timeMode,
			'startDate' => $this->startDate,
			'endDate' => $this->endDate,
			'days' => $this->days,
			'weekday' => $this->weekday,
			'occurrence' => $this->occurrence,
			'weeks' => $this->weeks,
			'months' => $this->months,
			'startTime' => $this->startTime,
			'endTime' => $this->endTime,
		];
	}

	public function matchesDate(\DateTimeImmutable $localDate): bool
	{
		if (!$this->enabled) {
			return false;
		}

		$month = (int) $localDate->format('n');
		$weekday = strtolower($localDate->format('l'));
		$dateStr = $localDate->format('Y-m-d');
		$isoWeek = (int) $localDate->format('W');

		return match ($this->matchType) {
			self::MATCH_DATE_RANGE => null !== $this->startDate &&
				null !== $this->endDate &&
				$dateStr >= $this->startDate &&
				$dateStr <= $this->endDate,
			self::MATCH_WEEKDAYS => in_array($weekday, $this->days, true) &&
				([] === $this->months || in_array($month, $this->months, true)),
			self::MATCH_NTH_WEEKDAY_OF_MONTH => $weekday === $this->weekday &&
				null !== $this->occurrence &&
				([] === $this->months || in_array($month, $this->months, true)) &&
				self::matchesNthWeekdayOfMonth($localDate, $this->occurrence),
			self::MATCH_ISO_WEEKS => in_array($isoWeek, $this->weeks, true) &&
				([] === $this->days || in_array($weekday, $this->days, true)),
			self::MATCH_MONTHS => in_array($month, $this->months, true),
			default => false,
		};
	}

	public static function matchesNthWeekdayOfMonth(\DateTimeImmutable $localDate, int $occurrence): bool
	{
		$dayOfMonth = (int) $localDate->format('j');
		if ($occurrence > 0) {
			return intdiv($dayOfMonth - 1, 7) + 1 === $occurrence;
		}
		if (-1 === $occurrence) {
			$daysInMonth = (int) $localDate->format('t');

			return ($dayOfMonth + 7) > $daysInMonth;
		}

		return false;
	}
}
