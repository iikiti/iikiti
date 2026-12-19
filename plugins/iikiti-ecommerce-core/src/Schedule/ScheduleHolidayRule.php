<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Schedule;

/**
 * Holiday rule overriding base weekly operating hours on a matching local calendar date.
 */
final readonly class ScheduleHolidayRule
{
	public const RECURRENCE_FIXED_DATE = 'fixed_date';
	public const RECURRENCE_FLOATING_NTH_WEEKDAY = 'floating_nth_weekday';
	public const RECURRENCE_ONE_OFF = 'one_off';

	public const MODE_CLOSED = 'closed';
	public const MODE_MODIFIED_HOURS = 'modified_hours';

	/**
	 * @param list<array{open: string, close: string}> $hours
	 */
	public function __construct(
		public string $id,
		public string $name,
		public bool $enabled,
		public string $recurrence,
		public string $mode,
		public ?int $month = null,
		public ?int $day = null,
		public ?string $weekday = null,
		public ?int $occurrence = null,
		public ?string $date = null,
		public array $hours = [],
	) {
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$hours = [];
		if (isset($data['hours']) && is_array($data['hours'])) {
			foreach ($data['hours'] as $window) {
				if (is_array($window) && isset($window['open'], $window['close']) && is_string($window['open']) && is_string($window['close'])) {
					$hours[] = [
						'open' => trim($window['open']),
						'close' => trim($window['close']),
					];
				}
			}
		}

		return new self(
			id: isset($data['id']) && is_string($data['id']) ? trim($data['id']) : '',
			name: isset($data['name']) && is_string($data['name']) ? trim($data['name']) : '',
			enabled: isset($data['enabled']) ? (bool) $data['enabled'] : true,
			recurrence: isset($data['recurrence']) && is_string($data['recurrence']) ? trim($data['recurrence']) : '',
			mode: isset($data['mode']) && is_string($data['mode']) ? trim($data['mode']) : self::MODE_CLOSED,
			month: isset($data['month']) && is_int($data['month']) ? $data['month'] : null,
			day: isset($data['day']) && is_int($data['day']) ? $data['day'] : null,
			weekday: isset($data['weekday']) && is_string($data['weekday']) ? strtolower(trim($data['weekday'])) : null,
			occurrence: isset($data['occurrence']) && is_int($data['occurrence']) ? $data['occurrence'] : null,
			date: isset($data['date']) && is_string($data['date']) ? trim($data['date']) : null,
			hours: $hours,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'name' => $this->name,
			'enabled' => $this->enabled,
			'recurrence' => $this->recurrence,
			'mode' => $this->mode,
			'month' => $this->month,
			'day' => $this->day,
			'weekday' => $this->weekday,
			'occurrence' => $this->occurrence,
			'date' => $this->date,
			'hours' => $this->hours,
		];
	}

	public function matchesDate(\DateTimeImmutable $localDate): bool
	{
		if (!$this->enabled) {
			return false;
		}

		$month = (int) $localDate->format('n');
		$day = (int) $localDate->format('j');
		$weekday = strtolower($localDate->format('l'));

		return match ($this->recurrence) {
			self::RECURRENCE_FIXED_DATE => $month === $this->month && $day === $this->day,
			self::RECURRENCE_FLOATING_NTH_WEEKDAY => $month === $this->month &&
				$weekday === $this->weekday &&
				null !== $this->occurrence &&
				ScheduleClosureRule::matchesNthWeekdayOfMonth($localDate, $this->occurrence),
			self::RECURRENCE_ONE_OFF => null !== $this->date && $localDate->format('Y-m-d') === $this->date,
			default => false,
		};
	}
}
