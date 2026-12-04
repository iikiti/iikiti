<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Search\Table\SearchIndexTableProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class SearchIndexTableProviderTest extends TestCase
{
	public function testSkipsNonSearchPrefixAndCachesSuccessfulLookupAndInvalidates(): void
	{
		$connection = self::createMock(Connection::class);
		$connection->expects(self::exactly(2))->
			method('fetchFirstColumn')->
			willReturnOnConsecutiveCalls(['frontend'], ['frontend', 'docs']);

		$cache = new ArrayAdapter();
		$provider = new SearchIndexTableProvider($connection, $cache, 'iikiti_iikiti');

		// Non-search_ prefix never touches DB
		self::assertNull($provider->findTable('users'));

		// First call hits DB and populates cache
		self::assertNotNull($provider->findTable('search_frontend'));
		// Second call hits memo/cache (no extra DB query)
		self::assertNotNull($provider->findTable('search_frontend'));
		self::assertNull($provider->findTable('search_docs'));

		// After invalidation, next lookup queries DB again and sees new index
		$provider->invalidateCache();
		self::assertNotNull($provider->findTable('search_docs'));
	}

	public function testTransientDbFailureIsNotNegativeCached(): void
	{
		$connection = self::createMock(Connection::class);
		$connection->expects(self::exactly(2))->
			method('fetchFirstColumn')->
			willReturnOnConsecutiveCalls(
				self::throwException(new \RuntimeException('DB temporarily unavailable')),
				['frontend'],
			);

		$cache = new ArrayAdapter();
		$provider = new SearchIndexTableProvider($connection, $cache, 'iikiti_iikiti');

		self::assertNull($provider->findTable('search_frontend'));
		self::assertFalse($cache->hasItem(SearchIndexTableProvider::CACHE_KEY));
		self::assertNotNull($provider->findTable('search_frontend'));
	}
}
