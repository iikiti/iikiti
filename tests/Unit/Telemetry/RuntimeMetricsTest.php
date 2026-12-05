<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\CMS\Response\Composition\ResponseFragmentFormat;
use iikiti\CMS\Telemetry\RuntimeMetrics;
use iikiti\CMS\Telemetry\RuntimeMetricsSinkInterface;
use PHPUnit\Framework\TestCase;

final class RuntimeMetricsTest extends TestCase
{
	public function testZeroSinksIsNoOp(): void
	{
		$this->expectNotToPerformAssertions();
		$metrics = new RuntimeMetrics();
		$metrics->recordHttpRequest();
		$metrics->recordAsyncRequest('GET', 'https://example.com', 200, 12.5, false);
		$metrics->recordApiSubrequest('POST', 'https://api.local/pages', 201, 8.2, false);
		$metrics->recordFiberGroup(4, 1.5, 10.2, 0, 32);
		$metrics->recordComposition(ResponseFragmentFormat::Html, 3);
		$metrics->recordCacheLookup('rendered_fragments', true);
		$metrics->recordPluginCounter('iikiti-webhooks', 'deliveries', 1, ['status' => 'ok']);
		$metrics->recordPluginHistogram('iikiti-webhooks', 'latency', 12.3, ['status' => 'ok']);
	}

	public function testFansOutToAllSinksAndIsolatesExceptions(): void
	{
		$throwingSink = new class implements RuntimeMetricsSinkInterface {
			public function recordHttpRequest(): void
			{
				throw new \RuntimeException('boom');
			}

			public function recordAsyncRequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
			{
				throw new \RuntimeException('boom');
			}

			public function recordApiSubrequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
			{
				throw new \RuntimeException('boom');
			}

			public function recordFiberGroup(int $taskCount, float $workTimeMs, float $waitTimeMs, int $failures, int $capacity = 32): void
			{
				throw new \RuntimeException('boom');
			}

			public function recordComposition(ResponseFragmentFormat|string $format, int $fragmentCount): void
			{
				throw new \RuntimeException('boom');
			}

			public function recordCacheLookup(string $cache, bool $hit): void
			{
				throw new \RuntimeException('boom');
			}

			public function recordPluginCounter(string $pluginSlug, string $metric, int|float $value = 1, array $attributes = []): void
			{
				throw new \RuntimeException('boom');
			}

			public function recordPluginHistogram(string $pluginSlug, string $metric, float $value, array $attributes = []): void
			{
				throw new \RuntimeException('boom');
			}
		};

		$recordingSink = new class implements RuntimeMetricsSinkInterface {
			/** @var list<string> */
			public array $calls = [];

			public function recordHttpRequest(): void
			{
				$this->calls[] = 'http';
			}

			public function recordAsyncRequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
			{
				$this->calls[] = 'async';
			}

			public function recordApiSubrequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
			{
				$this->calls[] = 'api';
			}

			public function recordFiberGroup(int $taskCount, float $workTimeMs, float $waitTimeMs, int $failures, int $capacity = 32): void
			{
				$this->calls[] = sprintf('fiber:%d/%d', $taskCount, $capacity);
			}

			public function recordComposition(ResponseFragmentFormat|string $format, int $fragmentCount): void
			{
				$this->calls[] = 'composition';
			}

			public function recordCacheLookup(string $cache, bool $hit): void
			{
				$this->calls[] = sprintf('cache:%s:%s', $cache, $hit ? 'hit' : 'miss');
			}

			public function recordPluginCounter(string $pluginSlug, string $metric, int|float $value = 1, array $attributes = []): void
			{
				$this->calls[] = sprintf('plugin_counter:%s:%s:%s', $pluginSlug, $metric, (string) $value);
			}

			public function recordPluginHistogram(string $pluginSlug, string $metric, float $value, array $attributes = []): void
			{
				$this->calls[] = sprintf('plugin_hist:%s:%s:%s', $pluginSlug, $metric, (string) $value);
			}
		};

		$metrics = new RuntimeMetrics([$throwingSink, $recordingSink]);
		$metrics->recordHttpRequest();
		$metrics->recordAsyncRequest('GET', 'https://example.com', 200, 1.0, false);
		$metrics->recordApiSubrequest('GET', 'https://api.local/x', 200, 2.0, false);
		$metrics->recordFiberGroup(5, 1.0, 2.0, 0, 32);
		$metrics->recordComposition('html-dom', 2);
		$metrics->recordCacheLookup('database_query', false);
		$metrics->recordPluginCounter('iikiti-webhooks', 'deliveries', 2);
		$metrics->recordPluginHistogram('iikiti-webhooks', 'latency', 5.5);

		self::assertSame([
			'http',
			'async',
			'api',
			'fiber:5/32',
			'composition',
			'cache:database_query:miss',
			'plugin_counter:iikiti-webhooks:deliveries:2',
			'plugin_hist:iikiti-webhooks:latency:5.5',
		], $recordingSink->calls);
	}

	public function testGuardsNonFiniteAndNegativePluginValues(): void
	{
		$recordingSink = new class implements RuntimeMetricsSinkInterface {
			public int $calls = 0;

			public function recordHttpRequest(): void
			{
			}

			public function recordAsyncRequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
			{
			}

			public function recordApiSubrequest(string $method, string $url, ?int $status, float $durationMs, bool $failed, array $query = []): void
			{
			}

			public function recordFiberGroup(int $taskCount, float $workTimeMs, float $waitTimeMs, int $failures, int $capacity = 32): void
			{
			}

			public function recordComposition(ResponseFragmentFormat|string $format, int $fragmentCount): void
			{
			}

			public function recordCacheLookup(string $cache, bool $hit): void
			{
			}

			public function recordPluginCounter(string $pluginSlug, string $metric, int|float $value = 1, array $attributes = []): void
			{
				++$this->calls;
			}

			public function recordPluginHistogram(string $pluginSlug, string $metric, float $value, array $attributes = []): void
			{
				++$this->calls;
			}
		};

		$metrics = new RuntimeMetrics([$recordingSink]);
		$metrics->recordPluginCounter('iikiti-webhooks', 'deliveries', -1);
		$metrics->recordPluginCounter('iikiti-webhooks', 'deliveries', \NAN);
		$metrics->recordPluginCounter('iikiti-webhooks', 'deliveries', \INF);
		$metrics->recordPluginHistogram('iikiti-webhooks', 'latency', \NAN);
		$metrics->recordPluginHistogram('iikiti-webhooks', 'latency', \INF);

		self::assertSame(0, $recordingSink->calls);

		$metrics->recordPluginCounter('iikiti-webhooks', 'deliveries', 1);
		$metrics->recordPluginHistogram('iikiti-webhooks', 'latency', 0.0);
		self::assertSame(2, $recordingSink->calls);
	}
}
