<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Schedule;

/**
 * Immutable open time interval projected into concrete DateTimeImmutable bounds.
 */
final readonly class TimeWindow
{
	public function __construct(
		public \DateTimeImmutable $start,
		public \DateTimeImmutable $end,
	) {
		if ($end <= $start) {
			throw new \InvalidArgumentException('TimeWindow end must be strictly after start.');
		}
	}

	public function contains(\DateTimeImmutable $at): bool
	{
		return $at >= $this->start && $at < $this->end;
	}

	/**
	 * @return array{start: string, end: string}
	 */
	public function toArray(): array
	{
		return [
			'start' => $this->start->format(\DateTimeInterface::ATOM),
			'end' => $this->end->format(\DateTimeInterface::ATOM),
		];
	}
}
