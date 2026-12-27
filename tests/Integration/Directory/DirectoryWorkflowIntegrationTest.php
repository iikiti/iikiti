<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Directory;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\Extension\Directory\Entity\DirectoryDefinition;
use iikiti\Extension\Directory\Entity\DirectorySubmissionLink;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;
use iikiti\Extension\Directory\Privacy\DirectoryDataSubjectContributor;
use iikiti\Extension\Directory\Service\DirectoryOwnerEditTokenManager;
use iikiti\Extension\Directory\Service\DirectoryQueryService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DirectoryWorkflowIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private Connection $conn;
	private DatabaseTableNameResolver $tableNames;
	private int $testSiteId = 999_101;
	private int $otherSiteId = 999_102;

	protected function setUp(): void
	{
		self::bootKernel();
		$c = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $c->get(EntityManagerInterface::class);
		$this->em = $em;
		$this->conn = $em->getConnection();
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = $c->get(DatabaseTableNameResolver::class);
		$this->tableNames = $tableNames;
		$this->cleanup();
	}

	protected function tearDown(): void
	{
		$this->cleanup();
		parent::tearDown();
	}

	private function cleanup(): void
	{
		$siteIds = [$this->testSiteId, $this->otherSiteId];
		foreach (['directory_owner_edit_tokens', 'directory_submission_links', 'directory_submission_profiles', 'directory_definitions', 'directory_entry_index'] as $table) {
			$this->conn->executeStatement(
				sprintf('DELETE FROM %s WHERE site_id IN (:s1, :s2)', $this->tableNames->resolve($table)),
				['s1' => $siteIds[0], 's2' => $siteIds[1]],
			);
		}
		$this->em->clear();
	}

	public function testSystemTransitionRejectsDisallowedTransition(): void
	{
		/** @var ContentPublishingManager $pm */
		$pm = self::getContainer()->get(ContentPublishingManager::class);

		$this->expectException(BadRequestHttpException::class);
		$pm->applySystemTransition('customcontententry', 1, 'publish_now', [], $this->testSiteId);
	}

	public function testOwnerEditTokenLifecycleEnforcesSiteAndMaxUses(): void
	{
		$profile = new DirectorySubmissionProfile($this->testSiteId, 'int-jobs', 'Jobs', 1, 'job');
		$this->em->persist($profile);
		$this->em->flush();

		/** @var DirectoryOwnerEditTokenManager $manager */
		$manager = self::getContainer()->get(DirectoryOwnerEditTokenManager::class);
		$minted = $manager->mint($this->testSiteId, 5001, (int) $profile->getId(), 3600, maxUses: 1);

		// Cross-site fails closed with 404
		try {
			$manager->resolveAndVerify($minted['token'], $this->otherSiteId, consumeUse: false);
			self::fail('Expected 404 on cross-site token.');
		} catch (NotFoundHttpException) {
			self::assertTrue(true);
		}

		// Non-consuming verify leaves use intact
		$verified = $manager->resolveAndVerify($minted['token'], $this->testSiteId, consumeUse: false);
		self::assertSame(0, $verified->getUseCount());

		// First consuming verify succeeds
		$manager->resolveAndVerify($minted['token'], $this->testSiteId, consumeUse: true);

		// Second consuming verify fails closed (max_uses = 1 exhausted)
		$this->em->clear();
		$this->expectException(NotFoundHttpException::class);
		$manager->resolveAndVerify($minted['token'], $this->testSiteId, consumeUse: true);
	}

	public function testDirectoryQueryHandlesFacetsRangeNonNumericAndPagePastEnd(): void
	{
		$dir = new DirectoryDefinition($this->testSiteId, 'int-biz', 'Biz', 'biz_int');
		$dir->setFacetsConfig(['fields' => [
			'city' => ['kind' => 'exact'],
			'category' => ['kind' => 'taxonomy'],
			'price' => ['kind' => 'range'],
		]]);
		$dir->setSortConfig(['default' => 'newest', 'options' => ['price_asc' => ['field' => 'price', 'dir' => 'asc']]]);
		$this->em->persist($dir);
		$this->em->flush();

		$indexTable = $this->tableNames->resolve('directory_entry_index');
		$this->conn->executeStatement(
			sprintf(
				"INSERT INTO %s (entry_id, site_id, content_type_slug, title, slug, path, is_published, publish_state, latitude, longitude, facet_values, sort_values, term_ids, search_vector, updated_at)
				 VALUES
				 (999001, :siteId, 'biz_int', 'Alpha Coffee', 'alpha', '/biz/alpha', TRUE, 'published', 40.71, -74.00, '{\"city\":\"NYC\",\"price\":\"15\"}'::jsonb, '{\"price\":\"15\"}'::jsonb, ARRAY[10,20]::bigint[], to_tsvector('english', 'Alpha Coffee NYC'), NOW()),
				 (999002, :siteId, 'biz_int', 'Beta Bakery', 'beta', '/biz/beta', TRUE, 'published', 40.72, -73.99, '{\"city\":\"LA\",\"price\":\"not_a_number\"}'::jsonb, '{\"price\":\"99\"}'::jsonb, ARRAY[20]::bigint[], to_tsvector('english', 'Beta Bakery LA'), NOW())",
				$indexTable,
			),
			['siteId' => $this->testSiteId],
		);

		/** @var DirectoryQueryService $query */
		$query = self::getContainer()->get(DirectoryQueryService::class);

		// Range filter MUST NOT throw PostgreSQL 22P02 on 'not_a_number'
		$rangeRes = $query->query($dir, ['f' => ['price' => ['min' => 10, 'max' => 20]]], bypassSharedCache: true);
		self::assertSame(1, $rangeRes['total']);
		self::assertSame('Alpha Coffee', $rangeRes['items'][0]['title']);

		// Multi-value exact filter
		$cityRes = $query->query($dir, ['f' => ['city' => ['NYC', 'LA']]], bypassSharedCache: true);
		self::assertSame(2, $cityRes['total']);
		self::assertNotEmpty($cityRes['facets']['city']);
		self::assertNotEmpty($cityRes['facets']['category']);

		// Page past end still reports accurate total
		$pastEnd = $query->query($dir, ['page' => 50, 'limit' => 10], bypassSharedCache: true);
		self::assertSame(2, $pastEnd['total']);
		self::assertSame([], $pastEnd['items']);

		// Taxonomy filter
		$taxRes = $query->query($dir, ['f' => ['category' => [10]]], bypassSharedCache: true);
		self::assertSame(1, $taxRes['total']);
	}

	public function testDsarContributorFailsClosedWithoutSiteIdAndErasesWithinSite(): void
	{
		$profile = new DirectorySubmissionProfile($this->testSiteId, 'int-dsar', 'DSAR Profile', 1, 'biz');
		$this->em->persist($profile);
		$this->em->flush();

		$email = 'dsar-dir@example.com';
		$link = new DirectorySubmissionLink($this->testSiteId, (int) $profile->getId(), 7001, null, 4242);
		$link->setSubmitterEmailHash(hash('sha256', $email));
		$link->setPendingEditPayload(['title' => 'Pending']);
		$this->em->persist($link);
		$this->em->flush();

		/** @var DirectoryOwnerEditTokenManager $tokenManager */
		$tokenManager = self::getContainer()->get(DirectoryOwnerEditTokenManager::class);
		$tokenManager->mint($this->testSiteId, 7001, (int) $profile->getId(), 3600);

		/** @var DirectoryDataSubjectContributor $contributor */
		$contributor = self::getContainer()->get(DirectoryDataSubjectContributor::class);

		// Missing siteId fails closed (returns 0 records)
		$noSiteExport = $contributor->exportSubjectData(
			new DataSubjectIdentifier(siteId: 0, email: $email, userId: 4242),
			new DataSubjectExportContext(includeAttachments: false, maxRecordsPerCategory: 10, siteId: 0),
		);
		self::assertSame(0, $noSiteExport->recordCount);

		// Scoped export finds record
		$export = $contributor->exportSubjectData(
			new DataSubjectIdentifier(siteId: $this->testSiteId, email: $email),
			new DataSubjectExportContext(includeAttachments: false, maxRecordsPerCategory: 10, siteId: $this->testSiteId),
		);
		self::assertSame(1, $export->recordCount);

		// Scoped erasure clears hash + pending payload and revokes active tokens
		$erase = $contributor->eraseSubjectData(
			new DataSubjectIdentifier(siteId: $this->testSiteId, email: $email),
			new DataSubjectErasureContext(siteId: $this->testSiteId, requestUuid: 'req-2'),
		);
		self::assertSame(1, $erase->affectedCount);
		self::assertSame(1, $erase->details['tokensRevoked'] ?? 0);

		$this->em->refresh($link);
		self::assertNull($link->getSubmitterEmailHash());
		self::assertNull($link->getPendingEditPayload());
	}
}
