<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Merchandising;

use iikiti\CMS\Cache\CachingStrategyRegistry;
use iikiti\CMS\Search\Merchandising\SearchMerchandisingCache;
use iikiti\CMS\Search\Repository\SearchMerchandisingRuleRepository;
use iikiti\CMS\Search\Repository\SearchSynonymRepository;
use iikiti\CMS\Service\CacheState;
use iikiti\CMS\Service\DatabaseCacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class SearchMerchandisingCacheTest extends TestCase
{
	public function testCachesRawDefinitionsAndInvalidatesViaGenerationBump(): void
	{
		$pool = new ArrayAdapter();
		$cacheManager = new DatabaseCacheManager($pool, new CacheState(), new CachingStrategyRegistry([]));

		$synRepo = $this->createMock(SearchSynonymRepository::class);
		$synRepo->expects(self::exactly(2))->
			method('findEnabledForSiteAndIndex')->
			with(1, 'frontend')->
			willReturn([]);

		$ruleRepo = $this->createMock(SearchMerchandisingRuleRepository::class);
		$ruleRepo->expects(self::exactly(2))->
			method('findEnabledForSiteAndIndex')->
			with(1, 'frontend')->
			willReturn([]);

		$cache = new SearchMerchandisingCache($synRepo, $ruleRepo, $cacheManager, $pool);

		// First load populates L1 + L2
		$first = $cache->getRawDefinitions(1, 'frontend');
		self::assertSame(['synonyms' => [], 'rules' => []], $first);

		// Second load hits L1 memo
		$cache->getRawDefinitions(1, 'frontend');

		// Reset clears L1 memo; third load hits L2 cache.app
		$cache->reset();
		$cache->getRawDefinitions(1, 'frontend');

		// Generation bump invalidates both L1 & L2; fourth load queries repositories again
		$cache->invalidateRules();
		$cache->getRawDefinitions(1, 'frontend');
	}
}
