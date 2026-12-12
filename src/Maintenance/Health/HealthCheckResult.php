<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Health;

final readonly class HealthCheckResult
{
	public function __construct(
		public string $name,
		public bool $healthy,
		public float $latencyMs,
		public string $status = 'ok',
	) {
	}

	/**
	 * @return array{status:string,latencyMs:float}
	 */
	public function toArray(): array
	{
		return [
			'status' => $this->healthy ? $this->status : 'unavailable',
			'latencyMs' => round($this->latencyMs, 2),
		];
	}
}
