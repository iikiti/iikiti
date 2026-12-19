<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Schedule;

final readonly class ScheduleEvaluationResult
{
	/**
	 * @param list<TimeWindow> $todayWindows
	 */
	public function __construct(
		public bool $isOpen,
		public string $reason,
		public ?string $activeRuleLabel,
		public ?\DateTimeImmutable $currentWindowEnd,
		public ?\DateTimeImmutable $nextOpenAt,
		public ?\DateTimeImmutable $nextCloseAt,
		public string $timezone,
		public array $todayWindows = [],
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'isOpen' => $this->isOpen,
			'reason' => $this->reason,
			'activeRuleLabel' => $this->activeRuleLabel,
			'currentWindowEnd' => $this->currentWindowEnd?->format(\DateTimeInterface::ATOM),
			'nextOpenAt' => $this->nextOpenAt?->format(\DateTimeInterface::ATOM),
			'nextCloseAt' => $this->nextCloseAt?->format(\DateTimeInterface::ATOM),
			'timezone' => $this->timezone,
			'todayWindows' => array_map(static fn (TimeWindow $w): array => $w->toArray(), $this->todayWindows),
		];
	}
}
