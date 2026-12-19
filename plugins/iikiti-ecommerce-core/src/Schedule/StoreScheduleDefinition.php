<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Schedule;

/**
 * Immutable store/pickup operating schedule with weekly hours, closures, and holidays.
 */
final readonly class StoreScheduleDefinition
{
	public const WEEKDAYS = [
		'monday',
		'tuesday',
		'wednesday',
		'thursday',
		'friday',
		'saturday',
		'sunday',
	];

	/**
	 * @param array<string, list<array{open: string, close: string}>> $weeklyHours
	 * @param list<ScheduleClosureRule>                               $closureRules
	 * @param list<ScheduleHolidayRule>                               $holidays
	 */
	public function __construct(
		public string $timezone = 'UTC',
		public array $weeklyHours = [],
		public array $closureRules = [],
		public array $holidays = [],
	) {
	}

	public static function alwaysOpen(string $timezone = 'UTC'): self
	{
		$weekly = [];
		foreach (self::WEEKDAYS as $day) {
			$weekly[$day] = [['open' => '00:00', 'close' => '24:00']];
		}

		return new self($timezone, $weekly);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data, string $fallbackTimezone = 'UTC'): self
	{
		$timezone = isset($data['timezone']) && is_string($data['timezone']) && '' !== trim($data['timezone']) ?
			trim($data['timezone']) :
			$fallbackTimezone;

		$weeklyHours = [];
		if (isset($data['weeklyHours']) && is_array($data['weeklyHours'])) {
			foreach ($data['weeklyHours'] as $day => $windows) {
				if (!is_string($day) || !is_array($windows)) {
					continue;
				}
				$dayKey = strtolower(trim($day));
				$parsed = [];
				foreach ($windows as $window) {
					if (is_array($window) && isset($window['open'], $window['close']) && is_string($window['open']) && is_string($window['close'])) {
						$parsed[] = [
							'open' => trim($window['open']),
							'close' => trim($window['close']),
						];
					}
				}
				$weeklyHours[$dayKey] = $parsed;
			}
		}

		$closureRules = [];
		if (isset($data['closureRules']) && is_array($data['closureRules'])) {
			foreach ($data['closureRules'] as $rule) {
				if (is_array($rule)) {
					$closureRules[] = ScheduleClosureRule::fromArray($rule);
				}
			}
		}

		$holidays = [];
		if (isset($data['holidays']) && is_array($data['holidays'])) {
			foreach ($data['holidays'] as $holiday) {
				if (is_array($holiday)) {
					$holidays[] = ScheduleHolidayRule::fromArray($holiday);
				}
			}
		}

		return new self($timezone, $weeklyHours, $closureRules, $holidays);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'timezone' => $this->timezone,
			'weeklyHours' => $this->weeklyHours,
			'closureRules' => array_map(static fn (ScheduleClosureRule $r): array => $r->toArray(), $this->closureRules),
			'holidays' => array_map(static fn (ScheduleHolidayRule $h): array => $h->toArray(), $this->holidays),
		];
	}
}
