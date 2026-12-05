<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Sink;

use iikiti\CMS\Response\Composition\ResponseFragmentFormat;
use iikiti\CMS\Telemetry\RuntimeMetricsSinkInterface;
use iikiti\Extension\Telemetry\Rollup\RollupBuffer;

/**
 * Feeds coarse runtime counts/latency buckets into RollupBuffer for Purpose 2.
 */
final readonly class RollupRuntimeMetricsSink implements RuntimeMetricsSinkInterface
{
	public function __construct(
		private RollupBuffer $buffer,
	) {
	}

	public function recordHttpRequest(): void
	{
	}

	public function recordAsyncRequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
	{
		$this->buffer->increment('fiber_http_requests', $durationMs);
		if ($failed) {
			$this->buffer->increment('fiber_http_failures');
		}
	}

	public function recordApiSubrequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
	{
		$this->buffer->increment('business_api_requests', $durationMs);
	}

	public function recordFiberGroup(int $taskCount, float $workTimeMs, float $waitTimeMs, int $failures, int $capacity = 32): void
	{
		$this->buffer->increment('fiber_groups');
		if ($failures > 0) {
			$this->buffer->increment('fiber_task_failures', null, $failures);
		}
	}

	public function recordComposition(ResponseFragmentFormat|string $format, int $fragmentCount): void
	{
		$this->buffer->increment('response_compositions');
	}

	public function recordCacheLookup(string $cache, bool $hit): void
	{
		if ('rendered_fragments' === $cache) {
			$this->buffer->increment($hit ? 'cache_rendered_fragments_hit' : 'cache_rendered_fragments_miss');
		} elseif ('database_query' === $cache) {
			$this->buffer->increment($hit ? 'cache_database_query_hit' : 'cache_database_query_miss');
		}
	}

	public function recordPluginCounter(string $pluginSlug, string $metric, int|float $value = 1, array $attributes = []): void
	{
	}

	public function recordPluginHistogram(string $pluginSlug, string $metric, float $value, array $attributes = []): void
	{
	}
}
