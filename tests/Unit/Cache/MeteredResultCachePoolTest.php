<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache;

use iikiti\CMS\Cache\MeteredResultCachePool;
use iikiti\CMS\Response\Composition\ResponseFragmentFormat;
use iikiti\CMS\Telemetry\RuntimeMetrics;
use iikiti\CMS\Telemetry\RuntimeMetricsSinkInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class MeteredResultCachePoolTest extends TestCase
{
	public function testRecordsHitsAndMissesAndPassesThrough(): void
	{
		$inner = new ArrayAdapter();
		$sink = new class implements RuntimeMetricsSinkInterface {
			/** @var list<array{cache:string,hit:bool}> */
			public array $lookups = [];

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
				$this->lookups[] = ['cache' => $cache, 'hit' => $hit];
			}

			public function recordPluginCounter(string $pluginSlug, string $metric, int|float $value = 1, array $attributes = []): void
			{
			}

			public function recordPluginHistogram(string $pluginSlug, string $metric, float $value, array $attributes = []): void
			{
			}
		};

		$pool = new MeteredResultCachePool($inner, new RuntimeMetrics([$sink]));

		$missItem = $pool->getItem('db_cache_v1_foo');
		self::assertFalse($missItem->isHit());
		$missItem->set(['row' => 1]);
		$pool->save($missItem);

		$hitItem = $pool->getItem('db_cache_v1_foo');
		self::assertTrue($hitItem->isHit());
		self::assertSame(['row' => 1], $hitItem->get());

		$items = iterator_to_array($pool->getItems(['db_cache_v1_foo', 'db_cache_v1_missing']));
		self::assertTrue($items['db_cache_v1_foo']->isHit());
		self::assertFalse($items['db_cache_v1_missing']->isHit());

		self::assertSame([
			['cache' => 'database_query', 'hit' => false],
			['cache' => 'database_query', 'hit' => true],
			['cache' => 'database_query', 'hit' => true],
			['cache' => 'database_query', 'hit' => false],
		], $sink->lookups);
	}
}
