<?php

declare(strict_types=1);

namespace iikiti\CMS\Profiler;

use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Zero-overhead wrapper around Symfony Stopwatch for profiling CMS hot paths.
 *
 * Degrades to a direct callback invocation when Stopwatch is unavailable
 * (e.g. production installs with `--no-dev`). Tracks reentrant span depth so
 * nested calls of the same span name never throw LogicException, and records
 * completed outer spans so dev subrequest diagnostics can report active-request
 * timings before ProfilerListener closes the Stopwatch section.
 */
final class ProfilerTimer implements ResetInterface
{
	private const int MAX_RECORDED_TIMINGS = 128;

	/** @var array<string,int> */
	private array $activeDepth = [];

	/** @var list<array{name:string,category:string,duration_ms:float}> */
	private array $recordedTimings = [];

	public function __construct(
		private readonly ?Stopwatch $stopwatch = null,
	) {
	}

	public function isEnabled(): bool
	{
		return null !== $this->stopwatch;
	}

	/**
	 * @template T
	 *
	 * @param callable():T $callback
	 *
	 * @return T
	 */
	public function measure(string $name, callable $callback, ?string $category = null): mixed
	{
		if (null === $this->stopwatch) {
			return $callback();
		}

		$depth = ($this->activeDepth[$name] ?? 0) + 1;
		$this->activeDepth[$name] = $depth;

		$started = false;
		$startedAt = 0;
		if (1 === $depth) {
			$startedAt = hrtime(true);
			$this->stopwatch->start($name, $category);
			$started = true;
		}

		try {
			return $callback();
		} finally {
			$remaining = array_key_exists($name, $this->activeDepth) ? $this->activeDepth[$name] - 1 : 0;
			if ($remaining <= 0) {
				unset($this->activeDepth[$name]);
				if ($started) {
					if ($this->stopwatch->isStarted($name)) {
						$this->stopwatch->stop($name);
					}
					if (count($this->recordedTimings) < self::MAX_RECORDED_TIMINGS) {
						$this->recordedTimings[] = [
							'name' => $name,
							'category' => $category ?? 'default',
							'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
						];
					}
				}
			} else {
				$this->activeDepth[$name] = $remaining;
			}
		}
	}

	/**
	 * @return list<array{name:string,category:string,duration_ms:float}>
	 */
	public function getRecordedTimings(): array
	{
		return $this->recordedTimings;
	}

	public function reset(): void
	{
		$this->activeDepth = [];
		$this->recordedTimings = [];
	}
}
