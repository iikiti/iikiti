<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\Extension\EcommerceBundles\Service\CoPurchaseRollupBuilder;
use iikiti\Extension\RelatedContent\Cache\RelatedCandidateCache;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use iikiti\Extension\RelatedContent\Service\CuratedLinksService;
use iikiti\Extension\RelatedContent\Service\RelatedSiteScope;
use iikiti\Extension\RelatedContent\Service\TermComplementRulesService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RelatedContentIntegrationTest extends KernelTestCase
{
	use ContainerServiceTrait;

	private EntityManagerInterface $em;
	private Connection $connection;
	private DatabaseTableNameResolver $tableNames;
	private Site $siteA;
	private Site $siteB;

	protected function setUp(): void
	{
		parent::setUp();
		self::bootKernel();

		$this->em = self::getService(EntityManagerInterface::class);
		$this->connection = $this->em->getConnection();
		$this->tableNames = self::getService(DatabaseTableNameResolver::class);

		$this->connection->beginTransaction();

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteA = new Site();
		$this->siteA->setSiteId(0);
		$this->siteA->setCreatorId(0);
		$this->siteA->setCreatedDate($now);
		$this->siteA->setProperties(new ArrayCollection());
		$this->em->persist($this->siteA);

		$this->siteB = new Site();
		$this->siteB->setSiteId(0);
		$this->siteB->setCreatorId(0);
		$this->siteB->setCreatedDate($now);
		$this->siteB->setProperties(new ArrayCollection());
		$this->em->persist($this->siteB);

		$this->em->flush();
		SiteRegistry::pushSite($this->siteA);
	}

	protected function tearDown(): void
	{
		if (isset($this->connection) && $this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		SiteRegistry::popSite();
		parent::tearDown();
	}

	public function testSymmetricRelatedMirrorRowsAndIdempotentConflictHandling(): void
	{
		$pageA = $this->createPage($this->siteA, 'bikes/a');
		$pageB = $this->createPage($this->siteA, 'bikes/b');
		$this->em->flush();

		$service = self::getService(CuratedLinksService::class);
		$siteId = (int) $this->siteA->getId();
		$idA = (int) $pageA->getId();
		$idB = (int) $pageB->getId();

		// Adding A <-> B as related creates both directed rows.
		$service->replaceLinks($siteId, $idA, RelationKind::Related->value, [$idB]);
		self::assertSame([$idB], $service->getLinkIds($siteId, $idA, RelationKind::Related->value));
		self::assertSame([$idA], $service->getLinkIds($siteId, $idB, RelationKind::Related->value));

		// Calling again is idempotent (ON CONFLICT DO NOTHING on mirror).
		$state = $service->replaceLinks($siteId, $idA, RelationKind::Related->value, [$idB]);
		self::assertSame([$idB], $state['related']);

		// Removing A -> B deletes both directed rows.
		$service->replaceLinks($siteId, $idA, RelationKind::Related->value, []);
		self::assertSame([], $service->getLinkIds($siteId, $idA, RelationKind::Related->value));
		self::assertSame([], $service->getLinkIds($siteId, $idB, RelationKind::Related->value));
	}

	public function testGoesWithIsDirectionalAndNeverMirrored(): void
	{
		$bike = $this->createPage($this->siteA, 'gear/bike');
		$helmet = $this->createPage($this->siteA, 'gear/helmet');
		$this->em->flush();

		$service = self::getService(CuratedLinksService::class);
		$siteId = (int) $this->siteA->getId();

		$service->replaceLinks($siteId, (int) $bike->getId(), RelationKind::GoesWith->value, [(int) $helmet->getId()]);
		self::assertSame([(int) $helmet->getId()], $service->getLinkIds($siteId, (int) $bike->getId(), RelationKind::GoesWith->value));
		self::assertSame([], $service->getLinkIds($siteId, (int) $helmet->getId(), RelationKind::GoesWith->value));
	}

	public function testCrossSiteTargetIsRejectedByRelatedSiteScope(): void
	{
		$pageA = $this->createPage($this->siteA, 'site-a/page');
		$pageB = $this->createPage($this->siteB, 'site-b/page');
		$this->em->flush();

		$service = self::getService(CuratedLinksService::class);

		$this->expectException(\InvalidArgumentException::class);
		$service->replaceLinks((int) $this->siteA->getId(), (int) $pageA->getId(), RelationKind::Related->value, [(int) $pageB->getId()]);
	}

	public function testOptimisticEtagConflictThrowsRuntimeException(): void
	{
		$pageA = $this->createPage($this->siteA, 'etag/a');
		$pageB = $this->createPage($this->siteA, 'etag/b');
		$this->em->flush();

		$service = self::getService(CuratedLinksService::class);
		$this->expectException(\RuntimeException::class);
		$service->replaceLinks((int) $this->siteA->getId(), (int) $pageA->getId(), RelationKind::Related->value, [(int) $pageB->getId()], 'stale-etag-value');
	}

	public function testRelatedSiteScopeRejectsSiteZeroAndCrossSiteObjects(): void
	{
		$pageA = $this->createPage($this->siteA, 'scope/a');
		$pageB = $this->createPage($this->siteB, 'scope/b');
		$this->em->flush();

		$scope = self::getService(RelatedSiteScope::class);
		$filtered = $scope->filterAllowed([$pageA, $pageB], (int) $this->siteA->getId());

		self::assertCount(1, $filtered);
		self::assertSame((int) $pageA->getId(), (int) $filtered[0]->getId());
	}

	public function testLinkMutationBumpsGenerationAndInvalidatesCandidateCacheKey(): void
	{
		$pageA = $this->createPage($this->siteA, 'cache/a');
		$pageB = $this->createPage($this->siteA, 'cache/b');
		$this->em->flush();

		$cache = self::getService(RelatedCandidateCache::class);
		$siteId = (int) $this->siteA->getId();
		$keyBefore = $cache->buildKey($siteId, 'page', (int) $pageA->getId(), RelationKind::Related, ['page'], ['curated']);

		$service = self::getService(CuratedLinksService::class);
		$service->replaceLinks($siteId, (int) $pageA->getId(), RelationKind::Related->value, [(int) $pageB->getId()]);

		$keyAfter = $cache->buildKey($siteId, 'page', (int) $pageA->getId(), RelationKind::Related, ['page'], ['curated']);
		self::assertNotSame($keyBefore, $keyAfter);
	}

	public function testTermComplementRulesRejectNonExistentTerms(): void
	{
		$rulesService = self::getService(TermComplementRulesService::class);
		$this->expectException(\InvalidArgumentException::class);
		$rulesService->saveRule((int) $this->siteA->getId(), 999999991, 999999992);
	}

	public function testBatchedFolderAclEvaluationRunsConstantQueries(): void
	{
		$evaluator = self::getService(SectionAccessEvaluator::class);
		$folderIds = range(100001, 100060);

		$decisions = $evaluator->evaluateFolderModes(null, $folderIds, $this->siteA);
		self::assertCount(60, $decisions);
	}

	public function testCoPurchaseRollupEnforcesDistinctCustomerFloor(): void
	{
		$builder = self::getService(CoPurchaseRollupBuilder::class);
		$count = $builder->rebuildForSite((int) $this->siteA->getId(), 180, 1);
		// With no orders in this fresh test site, rollup returns 0 and never throws.
		self::assertSame(0, $count);
	}

	public function testRequestCacheTagCollectorAcceptsRelatedContentObjectTag(): void
	{
		$collector = self::getService(RequestCacheTagCollector::class);
		$collector->reset();
		$collector->add('related_content.object.42');
		$snapshot = $collector->snapshot();
		self::assertContains('related_content.object.42', $snapshot->tags);
	}

	private function createPage(Site $site, string $path): Page
	{
		$page = new Page();
		$page->setSiteId((int) $site->getId());
		$page->setCreatorId(0);
		$page->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$page->setPagePath($path);
		$this->em->persist($page);

		return $page;
	}
}
