<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache\Tag;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Cache\Tag\EdgeCacheMetadata;
use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Web\BlockEditor\Render\RenderCacheTagCollector;
use PHPUnit\Framework\TestCase;

final class RequestCacheTagCollectorTest extends TestCase
{
	public function testCollectsDeduplicatesAndResets(): void
	{
		$collector = new RequestCacheTagCollector(new CacheTag('stg_'));
		$collector->addSite(1);
		$collector->addObject(10);
		$collector->addObject(10);
		$collector->addListing(1, 'page');
		$collector->add('invalid tag!');
		$collector->capMaxAge(600);
		$collector->capMaxAge(120);
		$collector->capMaxAge(0);
		$collector->capMaxAge(-5);

		$snapshot = $collector->snapshot();
		self::assertTrue($snapshot->cacheable);
		self::assertSame(['stg_site_1', 'stg_obj_10', 'stg_list_1_page'], $snapshot->tags);
		self::assertSame(120, $snapshot->maxAge);

		$collector->reset();
		$afterReset = $collector->snapshot();
		self::assertTrue($afterReset->cacheable);
		self::assertSame([], $afterReset->tags);
		self::assertNull($afterReset->maxAge);
	}

	public function testMergeAndsCacheableAndTakesMinMaxAge(): void
	{
		$requestCollector = new RequestCacheTagCollector(new CacheTag(''));
		$requestCollector->addSite(1);
		$requestCollector->capMaxAge(300);

		$widget = new RenderCacheTagCollector();
		$widget->add('obj_55');
		$widget->capMaxAge(90);
		$requestCollector->merge($widget);

		$snapshot = $requestCollector->snapshot();
		self::assertTrue($snapshot->cacheable);
		self::assertSame(['site_1', 'obj_55'], $snapshot->tags);
		self::assertSame(90, $snapshot->maxAge);

		$uncacheable = new RenderCacheTagCollector();
		$uncacheable->add('obj_99');
		$uncacheable->markUncacheable('consent-headers');
		$requestCollector->merge($uncacheable);

		$final = $requestCollector->snapshot();
		self::assertFalse($final->cacheable);
		self::assertSame(['site_1', 'obj_55', 'obj_99'], $final->tags);
		self::assertSame(['consent-headers'], $final->uncacheableReasons);
	}

	public function testEdgeCacheMetadataFromArrayFailsClosed(): void
	{
		self::assertFalse(EdgeCacheMetadata::fromArray(null)->cacheable);
		self::assertFalse(EdgeCacheMetadata::fromArray('invalid')->cacheable);
		self::assertFalse(EdgeCacheMetadata::fromArray([])->cacheable);
		self::assertFalse(EdgeCacheMetadata::fromArray(['cacheable' => 'true'])->cacheable);
		self::assertFalse(EdgeCacheMetadata::fromArray(['cacheable' => true, 'maxAge' => 0])->cacheable);

		$valid = EdgeCacheMetadata::fromArray([
			'cacheable' => true,
			'tags' => ['obj_1', 'bad tag', 'obj_1', 'site_2'],
			'maxAge' => 180,
		]);
		self::assertTrue($valid->cacheable);
		self::assertSame(['obj_1', 'site_2'], $valid->tags);
		self::assertSame(180, $valid->maxAge);
	}
}
