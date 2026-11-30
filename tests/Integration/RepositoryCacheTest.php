<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Cache\Strategy\DoctrineResultCacheStrategy;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\CacheState;
use iikiti\CMS\Service\DatabaseCacheManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Functional tests for repository-level database query caching against a
 * real database. The test database schema must exist; tests are skipped when
 * the database is unavailable.
 */
final class RepositoryCacheTest extends KernelTestCase
{
	private const REGISTRY_DOMAIN = 'registry.example.com';

	private EntityManagerInterface $em;
	private SiteRepository $repository;
	private CacheState $cacheState;
	private DatabaseCacheManager $cacheManager;

	/** @var array<int,int> */
	private array $createdSiteIds = [];

	/** @var array<int,int> */
	private array $registrySiteIds = [];

	/** @var array<int,int> map of site id => property creator user id */
	private array $siteCreators = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var EntityManagerInterface $em */
		$em = $container->get('doctrine.orm.entity_manager');
		try {
			$em->getConnection()->executeQuery('SELECT 1');
		} catch (\Throwable $e) {
			self::markTestSkipped('Database not available: '.$e->getMessage());
		}

		$this->em = $em;
		/** @var CacheState $cacheState */
		$cacheState = $container->get(CacheState::class);
		$this->cacheState = $cacheState;
		/** @var DatabaseCacheManager $cacheManager */
		$cacheManager = $container->get(DatabaseCacheManager::class);
		$this->cacheManager = $cacheManager;

		$this->cleanupLeftoverSites();

		// Seed a registry site and initialize the request-scoped site context.
		$registryDomain = self::REGISTRY_DOMAIN;
		$this->registrySiteIds[] = $this->insertSite($registryDomain, true);

		/** @var RequestStack $requestStack */
		$requestStack = $container->get(RequestStack::class);
		$requestStack->push(Request::create('http://'.$registryDomain));
		$siteRegistry = $container->get(SiteRegistry::class);
		self::assertInstanceOf(SiteRegistry::class, $siteRegistry);
		$siteRegistry->initializeForRequest();

		/** @var SiteRepository $repository */
		$repository = $em->getRepository(Site::class);
		$this->repository = $repository;

		$current = SiteRegistry::getCurrent();
		self::assertInstanceOf(Site::class, $current);

		$this->cacheState->enable();
	}

	protected function tearDown(): void
	{
		if (isset($this->em) && $this->em->getConnection()->isConnected()) {
			$this->deleteEntityRows(array_merge($this->createdSiteIds, $this->registrySiteIds));
		}

		parent::tearDown();
	}

	public function testFindByDomainReturnsSeedData(): void
	{
		$domain = $this->seedSite(self::REGISTRY_DOMAIN);

		$sites = $this->repository->findByDomain($domain);

		self::assertCount(1, $sites);
		self::assertInstanceOf(Site::class, $sites[0]);
		self::assertSame($domain, $sites[0]->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue());
	}

	public function testCacheIsUsedOnSecondFetch(): void
	{
		$domain = $this->seedSite(self::REGISTRY_DOMAIN);
		self::assertCount(1, $this->repository->findByDomain($domain));

		// Cache the result, then remove the row behind Doctrine's back so any
		// cache hit must come from the cached result, not the database.
		$this->deleteSiteRows();
		$this->em->clear();

		$sites = $this->repository->findByDomain($domain);

		self::assertCount(1, $sites);
		self::assertInstanceOf(Site::class, $sites[0]);
		// The cached raw result is re-hydrated even though the rows were
		// deleted behind Doctrine's back, proving the result came from cache.
		self::assertSame($this->createdSiteIds[0], (int) $sites[0]->getId());
	}

	public function testCacheDisabledPerQuery(): void
	{
		$domain = $this->seedSite(self::REGISTRY_DOMAIN);
		self::assertCount(
			1,
			$this->repository->findByProperty(Site::DOMAIN_PROPERTY_KEY, $domain, ['cache' => false])
		);

		$this->deleteSiteRows();
		$this->em->clear();

		$sites = $this->repository->findByProperty(Site::DOMAIN_PROPERTY_KEY, $domain, ['cache' => false]);

		self::assertCount(0, $sites);
	}

	public function testCacheDisabledPerRequest(): void
	{
		$domain = $this->seedSite(self::REGISTRY_DOMAIN);
		self::assertCount(1, $this->repository->findByDomain($domain));

		$this->cacheState->disable();
		$this->deleteSiteRows();
		$this->em->clear();

		$sites = $this->repository->findByDomain($domain);

		self::assertCount(0, $sites);
	}

	public function testInvalidationBumpsGeneration(): void
	{
		$generationBefore = $this->cacheManager->getGeneration(Site::class);

		$this->cacheManager->invalidate(Site::class);

		self::assertSame($generationBefore + 1, $this->cacheManager->getGeneration(Site::class));
	}

	public function testInvalidatedEntityIsRefetchedFromDatabase(): void
	{
		$domain = $this->seedSite(self::REGISTRY_DOMAIN);
		self::assertCount(
			1,
			$this->repository->findByProperty(Site::DOMAIN_PROPERTY_KEY, $domain, ['cacheTTL' => 3600])
		);

		$this->cacheManager->invalidate(Site::class);
		$this->em->clear();

		$sites = $this->repository->findByProperty(Site::DOMAIN_PROPERTY_KEY, $domain);

		self::assertCount(1, $sites);
	}

	public function testFindOneByUsesCaching(): void
	{
		$domain = $this->seedSite(self::REGISTRY_DOMAIN);
		$site = $this->repository->findOneBy(['id' => $this->createdSiteIds[0]]);

		self::assertInstanceOf(Site::class, $site);
		self::assertSame($domain, $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue());
	}

	public function testStrategiesAreSelectableThroughRegistry(): void
	{
		self::assertSame(
			DoctrineResultCacheStrategy::NAME,
			$this->cacheManager->getStrategy()->getName()
		);

		$this->cacheState->setOverrideStrategy('none');
		self::assertSame('none', $this->cacheManager->getStrategy()->getName());
	}

	/**
	 * Seeds a single Site with a unique domain property using raw SQL so the
	 * cache layer (and not the identity map) is what's under test.
	 */
	private function seedSite(string $domain): string
	{
		$uniqueDomain = $domain.'.'.substr(bin2hex(random_bytes(4)), 0, 8);
		$this->createdSiteIds[] = $this->insertSite($uniqueDomain, true);

		$found = $this->repository->findByProperty(Site::DOMAIN_PROPERTY_KEY, $uniqueDomain, ['cache' => false]);
		self::assertCount(1, $found, 'Seed data could not be queried back.');

		return $uniqueDomain;
	}

	private function insertSite(string $domain, bool $track = false): int
	{
		// ObjectProperty.creator is a OneToOne to User; every property needs
		// its own creator user row.
		$userRow = $this->em->getConnection()->executeQuery(
			'INSERT INTO iikiti_iikiti.object_lookup (created_date, creator_id, site_id, type) '.
			"VALUES (NOW(), 0, 0, 'user') RETURNING id"
		)->fetchAssociative();
		$userId = (int) ($userRow['id'] ?? 0);

		$siteRow = $this->em->getConnection()->executeQuery(
			'INSERT INTO iikiti_iikiti.object_lookup (created_date, creator_id, site_id, type) '.
			"VALUES (NOW(), 0, 0, 'site') RETURNING id"
		)->fetchAssociative();
		$siteId = (int) ($siteRow['id'] ?? 0);

		$this->em->getConnection()->executeStatement(
			'INSERT INTO iikiti_iikiti.object_properties (object_id, name, value, created, creator_id) '.
			'VALUES (:object_id, :name, :value, NOW(), :creator_id)',
			[
				'object_id' => $siteId,
				'name' => Site::DOMAIN_PROPERTY_KEY,
				'value' => json_encode($domain, JSON_THROW_ON_ERROR),
				'creator_id' => $userId,
			]
		);

		if ($track) {
			$this->siteCreators[$siteId] = $userId;
		}

		return $siteId;
	}

	private function deleteSiteRows(): void
	{
		$this->deleteEntityRows($this->createdSiteIds);
	}

	/**
	 * Deletes the properties, sites and their creator users for the given
	 * site ids, respecting foreign key ordering.
	 *
	 * @param array<int,int> $siteIds
	 */
	private function deleteEntityRows(array $siteIds): void
	{
		foreach ($siteIds as $id) {
			$this->em->getConnection()->executeStatement(
				'DELETE FROM iikiti_iikiti.object_properties WHERE object_id = :id',
				['id' => $id]
			);
		}
		foreach ($siteIds as $id) {
			$this->em->getConnection()->executeStatement(
				'DELETE FROM iikiti_iikiti.object_lookup WHERE id = :id',
				['id' => $id]
			);
			$creatorId = $this->siteCreators[$id] ?? null;
			if (null !== $creatorId) {
				$this->em->getConnection()->executeStatement(
					'DELETE FROM iikiti_iikiti.object_lookup WHERE id = :id',
					['id' => $creatorId]
				);
			}
		}
	}

	/**
	 * Remove site rows leftover from interrupted runs so each test starts
	 * from a clean slate.
	 */
	private function cleanupLeftoverSites(): void
	{
		$rows = $this->em->getConnection()->fetchAllAssociative(
			'SELECT DISTINCT object_id, creator_id FROM iikiti_iikiti.object_properties '.
			'WHERE name = :name AND value::text LIKE :pattern',
			[
				'name' => Site::DOMAIN_PROPERTY_KEY,
				'pattern' => '"'.self::REGISTRY_DOMAIN.'%',
			],
		);
		if ([] === $rows) {
			return;
		}

		$siteIds = [];
		$creatorIds = [];
		foreach ($rows as $row) {
			$siteIds[] = (int) $row['object_id'];
			$creatorId = (int) ($row['creator_id'] ?? 0);
			if ($creatorId > 0) {
				$creatorIds[] = $creatorId;
			}
		}
		$siteIds = array_values(array_unique($siteIds));
		$creatorIds = array_values(array_unique($creatorIds));

		foreach ($siteIds as $id) {
			$this->em->getConnection()->executeStatement(
				'DELETE FROM iikiti_iikiti.object_properties WHERE object_id = :id',
				['id' => $id],
			);
			$this->em->getConnection()->executeStatement(
				'DELETE FROM iikiti_iikiti.object_lookup WHERE id = :id',
				['id' => $id],
			);
		}
		foreach ($creatorIds as $creatorId) {
			$this->em->getConnection()->executeStatement(
				'DELETE FROM iikiti_iikiti.object_lookup WHERE id = :id',
				['id' => $creatorId],
			);
		}
	}
}
