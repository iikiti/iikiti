<?php

declare(strict_types=1);

namespace iikiti\CMS\Telemetry;

use iikiti\CMS\Response\Composition\ResponseFragmentFormat;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Consumer of core and plugin runtime telemetry signals (dev profiler, OTLP exporter, rollups).
 */
#[AutoconfigureTag('iikiti.runtime_metrics_sink')]
interface RuntimeMetricsSinkInterface
{
	public function recordHttpRequest(): void;

	/** @param array<array-key,mixed> $query */
	public function recordAsyncRequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void;

	/** @param array<array-key,mixed> $query */
	public function recordApiSubrequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void;

	public function recordFiberGroup(int $taskCount, float $workTimeMs, float $waitTimeMs, int $failures, int $capacity = 32): void;

	public function recordComposition(ResponseFragmentFormat|string $format, int $fragmentCount): void;

	public function recordCacheLookup(string $cache, bool $hit): void;

	/** @param array<string,int|float|bool|string> $attributes */
	public function recordPluginCounter(string $pluginSlug, string $metric, int|float $value = 1, array $attributes = []): void;

	/** @param array<string,int|float|bool|string> $attributes */
	public function recordPluginHistogram(string $pluginSlug, string $metric, float $value, array $attributes = []): void;
}
