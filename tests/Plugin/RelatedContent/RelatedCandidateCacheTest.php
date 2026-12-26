<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\RelatedContent;

use iikiti\CMS\Cache\CachingStrategyRegistry;
use iikiti\CMS\Service\CacheState;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\RelatedContent\Cache\RelatedCandidateCache;
use iikiti\Extension\RelatedContent\Cache\RelatedContentLinkGenerationMarker;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidate;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class RelatedCandidateCacheTest extends TestCase
{
	private function makeCacheManager(ArrayAdapter $pool): DatabaseCacheManager
	{
		return new DatabaseCacheManager(
			$pool,
			$this->createStub(CacheState::class),
			new CachingStrategyRegistry([]),
		);
	}

	public function testDifferentSourcesProduceDifferentKeys(): void
	{
		$pool = new ArrayAdapter();
		$manager = $this->makeCacheManager($pool);
		$cache = new RelatedCandidateCache($pool, $manager);

		$keyA = $cache->buildKey(1, 'page', 100, RelationKind::Related, ['page', 'product'], ['curated', 'vector']);
		$keyB = $cache->buildKey(1, 'page', 200, RelationKind::Related, ['page', 'product'], ['curated', 'vector']);

		self::assertNotSame($keyA, $keyB);
	}

	public function testGenerationBumpChangesKeyAndMissesCache(): void
	{
		$pool = new ArrayAdapter();
		$manager = $this->makeCacheManager($pool);
		$cache = new RelatedCandidateCache($pool, $manager);

		$keyBefore = $cache->buildKey(1, 'page', 100, RelationKind::Related, ['page'], ['curated']);
		$cache->set($keyBefore, [new RelatedCandidate(200, 'page', 'curated', 1.0)]);

		self::assertNotNull($cache->get($keyBefore));

		$manager->bumpGeneration(RelatedContentLinkGenerationMarker::class);
		$keyAfter = $cache->buildKey(1, 'page', 100, RelationKind::Related, ['page'], ['curated']);

		self::assertNotSame($keyBefore, $keyAfter);
		self::assertNull($cache->get($keyAfter));
	}

	public function testMalformedCachePayloadReturnsNull(): void
	{
		$pool = new ArrayAdapter();
		$manager = $this->makeCacheManager($pool);
		$cache = new RelatedCandidateCache($pool, $manager);

		$key = $cache->buildKey(1, 'page', 100, RelationKind::Related, ['page'], ['curated']);
		$item = $pool->getItem($key);
		$item->set([['id' => 'not-an-int', 'type' => 'page', 'source' => 'curated']]);
		$pool->save($item);

		self::assertNull($cache->get($key));
	}

	public function testOverLimitPayloadReturnsNull(): void
	{
		$pool = new ArrayAdapter();
		$manager = $this->makeCacheManager($pool);
		$cache = new RelatedCandidateCache($pool, $manager);

		$key = $cache->buildKey(1, 'page', 100, RelationKind::Related, ['page'], ['curated']);
		$oversized = [];
		for ($i = 1; $i <= RelatedCandidateCache::OVERFETCH_LIMIT + 1; ++$i) {
			$oversized[] = ['id' => $i, 'type' => 'page', 'source' => 'curated', 'score' => 1.0];
		}
		$item = $pool->getItem($key);
		$item->set($oversized);
		$pool->save($item);

		self::assertNull($cache->get($key));
	}
}
