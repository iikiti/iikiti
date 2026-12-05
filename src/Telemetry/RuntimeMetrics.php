<?php

declare(strict_types=1);

namespace iikiti\CMS\Telemetry;

use iikiti\CMS\Response\Composition\ResponseFragmentFormat;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Profiler-independent fan-out facade for runtime metrics.
 *
 * Isolates sink exceptions so telemetry never disrupts request handling.
 */
final class RuntimeMetrics
{
	/** @param iterable<RuntimeMetricsSinkInterface> $sinks */
	public function __construct(
		#[AutowireIterator('iikiti.runtime_metrics_sink')]
		private readonly iterable $sinks = [],
	) {
	}

	public function recordHttpRequest(): void
	{
		$this->dispatch(static fn (RuntimeMetricsSinkInterface $sink) => $sink->recordHttpRequest());
	}

	/** @param array<array-key,mixed> $query */
	public function recordAsyncRequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
	{
		$this->dispatch(static fn (RuntimeMetricsSinkInterface $sink) => $sink->recordAsyncRequest($method, $url, $status, $durationMs, $failed, $query));
	}

	/** @param array<array-key,mixed> $query */
	public function recordApiSubrequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
	{
		$this->dispatch(static fn (RuntimeMetricsSinkInterface $sink) => $sink->recordApiSubrequest($method, $url, $status, $durationMs, $failed, $query));
	}

	public function recordFiberGroup(int $taskCount, float $workTimeMs, float $waitTimeMs, int $failures, int $capacity = 32): void
	{
		$this->dispatch(static fn (RuntimeMetricsSinkInterface $sink) => $sink->recordFiberGroup($taskCount, $workTimeMs, $waitTimeMs, $failures, $capacity));
	}

	public function recordComposition(ResponseFragmentFormat|string $format, int $fragmentCount): void
	{
		$this->dispatch(static fn (RuntimeMetricsSinkInterface $sink) => $sink->recordComposition($format, $fragmentCount));
	}

	public function recordCacheLookup(string $cache, bool $hit): void
	{
		$this->dispatch(static fn (RuntimeMetricsSinkInterface $sink) => $sink->recordCacheLookup($cache, $hit));
	}

	/** @param array<string,int|float|bool|string> $attributes */
	public function recordPluginCounter(string $pluginSlug, string $metric, int|float $value = 1, array $attributes = []): void
	{
		if (is_float($value) && !is_finite($value)) {
			return;
		}
		if ($value < 0) {
			return;
		}

		$this->dispatch(static fn (RuntimeMetricsSinkInterface $sink) => $sink->recordPluginCounter($pluginSlug, $metric, $value, $attributes));
	}

	/** @param array<string,int|float|bool|string> $attributes */
	public function recordPluginHistogram(string $pluginSlug, string $metric, float $value, array $attributes = []): void
	{
		if (!is_finite($value)) {
			return;
		}

		$this->dispatch(static fn (RuntimeMetricsSinkInterface $sink) => $sink->recordPluginHistogram($pluginSlug, $metric, $value, $attributes));
	}

	/** @param \Closure(RuntimeMetricsSinkInterface):void $fn */
	private function dispatch(\Closure $fn): void
	{
		foreach ($this->sinks as $sink) {
			try {
				$fn($sink);
			} catch (\Throwable) {
				// Telemetry sinks must never disrupt application execution.
			}
		}
	}
}
