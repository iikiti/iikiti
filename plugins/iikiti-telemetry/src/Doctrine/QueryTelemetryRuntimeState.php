<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Doctrine;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Pure-PHP per-request/job runtime state for QueryTelemetryMiddleware.
 *
 * Holds zero DB dependencies so DBAL middleware never triggers circular DI.
 */
final class QueryTelemetryRuntimeState implements ResetInterface
{
	private bool $enabled = false;
	private bool $paused = false;
	private float $sampleRate = 0.05;
	private int $slowMs = 50;
	/** @var list<string> */
	private array $knownDiscriminators = [];

	/**
	 * @param list<string> $knownDiscriminators
	 */
	public function activate(float $sampleRate, int $slowMs, array $knownDiscriminators = []): void
	{
		$this->enabled = true;
		$this->paused = false;
		$this->sampleRate = max(0.0, min(1.0, $sampleRate));
		$this->slowMs = max(1, $slowMs);
		$this->knownDiscriminators = $knownDiscriminators;
	}

	public function deactivate(): void
	{
		$this->enabled = false;
	}

	public function isActive(): bool
	{
		return $this->enabled && !$this->paused;
	}

	public function pause(): void
	{
		$this->paused = true;
	}

	public function resume(): void
	{
		$this->paused = false;
	}

	public function getSlowMs(): int
	{
		return $this->slowMs;
	}

	public function getSampleRate(): float
	{
		return $this->sampleRate;
	}

	/** @return list<string> */
	public function getKnownDiscriminators(): array
	{
		return $this->knownDiscriminators;
	}

	public function shouldSample(): bool
	{
		if ($this->sampleRate <= 0.0) {
			return false;
		}
		if ($this->sampleRate >= 1.0) {
			return true;
		}

		return (mt_rand(1, 10000) / 10000.0) <= $this->sampleRate;
	}

	public function getSampleWeight(): int
	{
		if ($this->sampleRate <= 0.0) {
			return 1;
		}

		return max(1, (int) round(1.0 / $this->sampleRate));
	}

	public function reset(): void
	{
		$this->enabled = false;
		$this->paused = false;
		$this->knownDiscriminators = [];
	}
}
