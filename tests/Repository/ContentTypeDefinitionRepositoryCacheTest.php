<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Cache\CachingStrategyRegistry;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Service\CacheState;
use iikiti\CMS\Service\DatabaseCacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class ContentTypeDefinitionRepositoryCacheTest extends TestCase
{
	public function testRepositoryMethodsPassExplicitSiteSlugAndBootstrapTtlContext(): void
	{
		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getClassMetadata')->willReturn(new ClassMetadata(ContentTypeDefinition::class));
		$em->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($em));

		$registry = self::createStub(ManagerRegistry::class);
		$registry->method('getManagerForClass')->willReturn($em);

		$siteRegistry = self::createStub(SiteRegistry::class);
		$cacheManager = new DatabaseCacheManager(
			new ArrayAdapter(),
			self::createStub(CacheState::class),
			self::createStub(CachingStrategyRegistry::class),
			300,
			null,
			3600,
		);

		$captured = [];
		$repo = new class($registry, $siteRegistry, $cacheManager, $captured) extends ContentTypeDefinitionRepository {
			/** @var list<array<string,mixed>> */
			private array $capturedRef;

			/** @param list<array<string,mixed>> $captured */
			public function __construct(
				ManagerRegistry $registry,
				SiteRegistry $siteRegistry,
				DatabaseCacheManager $cacheManager,
				array &$captured,
			) {
				parent::__construct($registry, $siteRegistry, $cacheManager);
				$this->capturedRef = &$captured;
			}

			#[\Override]
			protected function _executeAndCache(QueryBuilder $qb, array $context = []): array
			{
				$this->capturedRef[] = $context;

				return [];
			}
		};

		$repo->findAllWithProperties();
		$repo->findAvailableForSite(1);
		$repo->findAvailableForSite(2);
		$repo->findBySlugForSite('article', 1);
		$repo->findBySlugForSite('product', 1);

		self::assertCount(5, $captured);

		// Verify bootstrap TTL, dependentClasses, and unfiltered options on all 3 methods
		foreach ($captured as $ctx) {
			self::assertSame([ObjectProperty::class], $ctx['dependentClasses'] ?? null);
			self::assertIsArray($ctx['options'] ?? null);
			self::assertSame(3600, $ctx['options']['cacheTTL'] ?? null);
			self::assertFalse($ctx['options']['filterBySite'] ?? true);
			self::assertFalse($ctx['options']['filterByPublished'] ?? true);
		}

		// Verify distinct cache keys for different siteIds and slugs
		$keySite1 = $cacheManager->generateCacheKey(ContentTypeDefinition::class, 'findAvailableForSite', $captured[1]);
		$keySite2 = $cacheManager->generateCacheKey(ContentTypeDefinition::class, 'findAvailableForSite', $captured[2]);
		self::assertNotSame($keySite1, $keySite2);

		$keySlugA = $cacheManager->generateCacheKey(ContentTypeDefinition::class, 'findBySlugForSite', $captured[3]);
		$keySlugB = $cacheManager->generateCacheKey(ContentTypeDefinition::class, 'findBySlugForSite', $captured[4]);
		self::assertNotSame($keySlugA, $keySlugB);

		// Verify invalidation on ContentTypeDefinition or ObjectProperty generation bump
		$cacheManager->invalidate(ContentTypeDefinition::class);
		$keyAfterEntityInvalidation = $cacheManager->generateCacheKey(ContentTypeDefinition::class, 'findAvailableForSite', $captured[1]);
		self::assertNotSame($keySite1, $keyAfterEntityInvalidation);

		$cacheManager->invalidate(ObjectProperty::class);
		$keyAfterPropertyInvalidation = $cacheManager->generateCacheKey(ContentTypeDefinition::class, 'findAvailableForSite', $captured[1]);
		self::assertNotSame($keyAfterEntityInvalidation, $keyAfterPropertyInvalidation);
	}
}
