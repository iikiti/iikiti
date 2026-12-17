<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Query;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Pure-PHP, zero-DB-dependency per-request/job buffer for normalized SQL query patterns.
 *
 * Kept strictly separate from QueryPatternFlusher so QueryTelemetryMiddleware never
 * introduces a circular DI dependency on Doctrine's DBAL Connection.
 *
 * @phpstan-type BufferedPatternEntry array{
 *     shape: NormalizedQueryShape,
 *     total_count: int,
 *     sampled_count: int,
 *     slow_count: int,
 *     total_duration_ms: float,
 *     max_duration_ms: float,
 *     b10: int,
 *     b50: int,
 *     b100: int,
 *     b250: int,
 *     b500: int,
 *     b1000: int,
 *     bgt1000: int
 * }
 */
final class QueryPatternBuffer implements ResetInterface
{
	public const int MAX_SHAPES_PER_REQUEST = 128;

	/** @var array<string,BufferedPatternEntry> */
	private array $entries = [];

	public function __construct(
		private readonly SqlShapeNormalizer $normalizer,
	) {
	}

	/**
	 * @param list<string> $knownDiscriminators
	 */
	public function record(
		string $sql,
		float $durationMs,
		bool $isSlow,
		int $weight = 1,
		array $knownDiscriminators = [],
	): void {
		if (!is_finite($durationMs) || $durationMs < 0.0 || $weight <= 0) {
			return;
		}

		$shape = $this->normalizer->normalize($sql, $knownDiscriminators);
		if (null === $shape) {
			return;
		}

		$hash = $shape->shapeHash;
		if (!isset($this->entries[$hash])) {
			if (count($this->entries) >= self::MAX_SHAPES_PER_REQUEST) {
				return;
			}
			$this->entries[$hash] = [
				'shape' => $shape,
				'total_count' => 0,
				'sampled_count' => 0,
				'slow_count' => 0,
				'total_duration_ms' => 0.0,
				'max_duration_ms' => 0.0,
				'b10' => 0,
				'b50' => 0,
				'b100' => 0,
				'b250' => 0,
				'b500' => 0,
				'b1000' => 0,
				'bgt1000' => 0,
			];
		}

		$entry = &$this->entries[$hash];
		$entry['total_count'] += $weight;
		++$entry['sampled_count'];
		if ($isSlow) {
			++$entry['slow_count'];
		}
		$entry['total_duration_ms'] += ($durationMs * $weight);
		if ($durationMs > $entry['max_duration_ms']) {
			$entry['max_duration_ms'] = $durationMs;
		}

		if ($durationMs <= 10.0) {
			$entry['b10'] += $weight;
		} elseif ($durationMs <= 50.0) {
			$entry['b50'] += $weight;
		} elseif ($durationMs <= 100.0) {
			$entry['b100'] += $weight;
		} elseif ($durationMs <= 250.0) {
			$entry['b250'] += $weight;
		} elseif ($durationMs <= 500.0) {
			$entry['b500'] += $weight;
		} elseif ($durationMs <= 1000.0) {
			$entry['b1000'] += $weight;
		} else {
			$entry['bgt1000'] += $weight;
		}
	}

	/** @return array<string,BufferedPatternEntry> */
	public function getBuffered(): array
	{
		return $this->entries;
	}

	/** @return array<string,BufferedPatternEntry> */
	public function drain(): array
	{
		$pending = $this->entries;
		$this->entries = [];

		return $pending;
	}

	public function reset(): void
	{
		$this->entries = [];
	}
}
