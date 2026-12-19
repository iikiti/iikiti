<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Dto;

final readonly class AvailableSlotDto
{
	public function __construct(
		public string $startAtUtc,
		public string $endAtUtc,
		public string $startAtLocal,
		public string $endAtLocal,
		public int $capacity,
		public int $remaining,
	) {
	}

	/**
	 * @return array<string, int|string>
	 */
	public function toArray(): array
	{
		return [
			'startAt' => $this->startAtUtc,
			'endAt' => $this->endAtUtc,
			'startAtLocal' => $this->startAtLocal,
			'endAtLocal' => $this->endAtLocal,
			'capacity' => $this->capacity,
			'remaining' => $this->remaining,
		];
	}
}
