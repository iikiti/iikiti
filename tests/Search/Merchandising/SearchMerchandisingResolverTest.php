<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Merchandising;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Merchandising\SearchMerchandisingCache;
use iikiti\CMS\Search\Merchandising\SearchMerchandisingResolver;
use iikiti\CMS\Search\Merchandising\SearchQueryRewriter;
use iikiti\CMS\Search\Repository\SearchMerchandisingRuleRepository;
use iikiti\CMS\Search\Repository\SearchSynonymRepository;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Service\DatabaseCacheManager;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

final class SearchMerchandisingResolverTest extends TestCase
{
	public function testFailClosedForAdminAndPrivateAndCrossSiteQueries(): void
	{
		$resolver = $this->createResolver([], []);

		$adminIndex = new SearchIndex('admin', 'Admin', SearchIndexType::Admin);
		$frontendIndex = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);

		self::assertNull($resolver->resolve($adminIndex, new SearchParams(assetSiteId: 1), 'laptop'));
		self::assertNull($resolver->resolve($frontendIndex, new SearchParams(assetSiteId: 1, includeAllSites: true), 'laptop'));
		self::assertNull($resolver->resolve($frontendIndex, new SearchParams(assetSiteId: 1, includePrivateAssets: true), 'laptop'));
		self::assertNull($resolver->resolve($frontendIndex, new SearchParams(assetSiteId: null), 'laptop'));
		self::assertNull($resolver->resolve($frontendIndex, new SearchParams(assetSiteId: 1, applyMerchandising: false), 'laptop'));
	}

	public function testEvaluatesScheduleInPhpAndResolvesPriorityConflicts(): void
	{
		$rules = [
			[
				'id' => 1,
				'siteId' => 1,
				'indexSlug' => 'frontend',
				'name' => 'Future promo',
				'priority' => 1,
				'matchType' => 'contains',
				'queryPattern' => 'laptop',
				'startsAt' => '2027-01-01T00:00:00+00:00',
				'endsAt' => '2027-02-01T00:00:00+00:00',
				'bannerConfig' => ['title' => 'Future'],
				'targets' => [],
			],
			[
				'id' => 2,
				'siteId' => 1,
				'indexSlug' => 'frontend',
				'name' => 'High priority pin',
				'priority' => 10,
				'matchType' => 'contains',
				'queryPattern' => 'laptop',
				'startsAt' => '2026-12-01T00:00:00+00:00',
				'endsAt' => '2027-01-01T00:00:00+00:00',
				'bannerConfig' => ['title' => 'Winter Sale', 'ctaUrl' => 'javascript:alert(1)', 'ctaLabel' => 'Click'],
				'targets' => [
					['id' => 1, 'action' => 'pin', 'objectType' => 'page', 'objectId' => 42, 'position' => 1, 'weight' => null],
					['id' => 2, 'action' => 'boost', 'objectType' => 'page', 'objectId' => 99, 'position' => null, 'weight' => 2.5],
				],
			],
			[
				'id' => 3,
				'siteId' => 1,
				'indexSlug' => 'frontend',
				'name' => 'Lower priority hide conflicting object',
				'priority' => 50,
				'matchType' => 'all_queries',
				'queryPattern' => '',
				'startsAt' => null,
				'endsAt' => null,
				'bannerConfig' => null,
				'targets' => [
					['id' => 3, 'action' => 'hide', 'objectType' => 'page', 'objectId' => 42, 'position' => null, 'weight' => null],
					['id' => 4, 'action' => 'hide', 'objectType' => 'page', 'objectId' => 77, 'position' => null, 'weight' => null],
				],
			],
		];

		$resolver = $this->createResolver([], $rules);
		$index = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		$now = new \DateTimeImmutable('2026-12-26T12:00:00+00:00');

		$plan = $resolver->resolve($index, new SearchParams(assetSiteId: 1), 'gaming laptop', $now);

		self::assertNotNull($plan);
		self::assertCount(1, $plan->pins);
		self::assertSame(42, $plan->pins[0]['objectId']);
		self::assertCount(1, $plan->hiddenTargets);
		self::assertSame(77, $plan->hiddenTargets[0]['objectId']);
		self::assertSame(['page:99' => 2.5], $plan->boostMultipliers);
		self::assertCount(1, $plan->banners);
		self::assertSame('Winter Sale', $plan->banners[0]['title']);
		self::assertArrayNotHasKey('ctaUrl', $plan->banners[0]);
	}

	public function testRejectsUnsafeRegexBackreferencesAndEscapedDelimiterBreakout(): void
	{
		$rules = [
			[
				'id' => 10,
				'siteId' => 1,
				'indexSlug' => 'frontend',
				'name' => 'Backref regex',
				'priority' => 10,
				'matchType' => 'regex',
				'queryPattern' => '(a)\1',
				'startsAt' => null,
				'endsAt' => null,
				'bannerConfig' => ['title' => 'Should Not Match'],
				'targets' => [],
			],
			[
				'id' => 11,
				'siteId' => 1,
				'indexSlug' => 'frontend',
				'name' => 'Valid escaped slash regex',
				'priority' => 20,
				'matchType' => 'regex',
				'queryPattern' => 'a\/b',
				'startsAt' => null,
				'endsAt' => null,
				'bannerConfig' => ['title' => 'Slash Match'],
				'targets' => [],
			],
		];

		$resolver = $this->createResolver([], $rules);
		$index = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);

		$plan = $resolver->resolve($index, new SearchParams(assetSiteId: 1), 'aa a/b');
		self::assertNotNull($plan);
		self::assertCount(1, $plan->banners);
		self::assertSame('Slash Match', $plan->banners[0]['title']);
	}

	/**
	 * @param list<array<string, mixed>> $synonyms
	 * @param list<array<string, mixed>> $rules
	 */
	private function createResolver(array $synonyms, array $rules): SearchMerchandisingResolver
	{
		$synRepo = $this->createStub(SearchSynonymRepository::class);
		$ruleRepo = $this->createStub(SearchMerchandisingRuleRepository::class);

		$cacheItem = $this->createStub(CacheItemInterface::class);
		$cacheItem->method('isHit')->willReturn(true);
		$cacheItem->method('get')->willReturn(['synonyms' => $synonyms, 'rules' => $rules]);

		$pool = $this->createStub(CacheItemPoolInterface::class);
		$pool->method('getItem')->willReturn($cacheItem);

		$cacheManager = new DatabaseCacheManager(
			$pool,
			new \iikiti\CMS\Service\CacheState(),
			new \iikiti\CMS\Cache\CachingStrategyRegistry([]),
		);
		$cache = new SearchMerchandisingCache($synRepo, $ruleRepo, $cacheManager, $pool);
		$conn = $this->createStub(Connection::class);

		return new SearchMerchandisingResolver($cache, new SearchQueryRewriter(), $conn);
	}
}
