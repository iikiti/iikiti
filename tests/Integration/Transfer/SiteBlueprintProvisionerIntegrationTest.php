<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Transfer;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Transfer\Blueprint\SiteBlueprintProvisioner;
use iikiti\CMS\Transfer\SiteTransferImporter;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SiteBlueprintProvisionerIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $entityManager;
	private Connection $connection;
	private DatabaseTableNameResolver $tableNames;
	private SiteBlueprintProvisioner $provisioner;
	private SiteTransferImporter $importer;
	private DatabaseCacheManager $cacheManager;
	private ?int $actorId = null;
	/** @var list<int> */
	private array $createdSiteIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		$this->entityManager = $container->get(EntityManagerInterface::class);
		$this->connection = $container->get(Connection::class);
		$this->tableNames = $container->get(DatabaseTableNameResolver::class);
		$this->provisioner = $container->get(SiteBlueprintProvisioner::class);
		$this->importer = $container->get(SiteTransferImporter::class);
		$this->cacheManager = $container->get(DatabaseCacheManager::class);

		$user = new User();
		$user->setProperties(new ArrayCollection());
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setProperty('username', 'bp_test_'.bin2hex(random_bytes(4)));
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->actorId = (int) $user->getId();
	}

	protected function tearDown(): void
	{
		foreach ($this->createdSiteIds as $siteId) {
			$this->cleanupSite($siteId);
		}
		if (null !== $this->actorId) {
			$this->connection->executeStatement(
				$this->sql('DELETE FROM audit_log_entries WHERE site_id IN (:siteIds) OR object_id = :actorId'),
				['siteIds' => $this->createdSiteIds ?: [-1], 'actorId' => $this->actorId],
				['siteIds' => ArrayParameterType::INTEGER, 'actorId' => ParameterType::INTEGER],
			);
			$this->connection->executeStatement(
				$this->sql('DELETE FROM object_properties WHERE object_id = :id'),
				['id' => $this->actorId],
			);
			$this->connection->executeStatement(
				$this->sql('DELETE FROM object_lookup WHERE id = :id'),
				['id' => $this->actorId],
			);
		}
		if ([] !== $this->createdSiteIds) {
			$this->cacheManager->bumpGeneration(Site::class);
		}
		parent::tearDown();
	}

	public function testProvisionBlogBlueprintVerifiesCanonicalPropertiesAndAudit(): void
	{
		$actor = $this->actor();
		$domain = 'bp-blog-'.bin2hex(random_bytes(3)).'.example.test';
		$result = $this->provisioner->provision('blog', 'Test Blog', $domain, $actor, activateRecommendedDefaults: false);
		$this->createdSiteIds[] = $result->siteId;

		self::assertSame(3, $result->importedCounts['Page'] ?? 0);
		self::assertSame(3, $result->importedCounts['CustomContentEntry'] ?? 0);
		self::assertSame(2, $result->importedCounts['NavigationMenu'] ?? 0);
		self::assertStringContainsString('?tour=blueprint:blog', $result->editorUrl);

		$this->entityManager->clear();
		$siteId = $result->siteId;
		$ctd = $this->entityManager->createQuery(
			'SELECT c FROM '.ContentTypeDefinition::class.' c WHERE c.site = :siteId',
		)->setParameter('siteId', $siteId)->getOneOrNullResult();
		self::assertInstanceOf(ContentTypeDefinition::class, $ctd);
		self::assertNotEmpty($ctd->getFieldSchema());

		$tax = $this->entityManager->createQuery(
			'SELECT t FROM '.Taxonomy::class.' t WHERE t.site = :siteId AND t.slug = :slug',
		)->setParameter('siteId', $siteId)->setParameter('slug', 'category')->getOneOrNullResult();
		self::assertInstanceOf(Taxonomy::class, $tax);
		self::assertSame('Categories', $tax->getLabel());

		$menu = $this->entityManager->createQuery(
			'SELECT m FROM '.NavigationMenu::class.' m WHERE m.site = :siteId AND m.slug = :slug',
		)->setParameter('siteId', $siteId)->setParameter('slug', 'primary')->getOneOrNullResult();
		self::assertInstanceOf(NavigationMenu::class, $menu);
		self::assertSame('Primary Navigation', $menu->getName());

		$rb = $this->entityManager->createQuery(
			'SELECT r FROM '.ReusableBlock::class.' r WHERE r.site = :siteId AND r.slug = :slug',
		)->setParameter('siteId', $siteId)->setParameter('slug', 'author-bio')->getOneOrNullResult();
		self::assertInstanceOf(ReusableBlock::class, $rb);
		self::assertArrayHasKey('main', $rb->getBlocks());

		$auditCount = (int) $this->connection->fetchOne(
			$this->sql('SELECT COUNT(*) FROM audit_log_entries WHERE action = :action AND site_id = :siteId'),
			['action' => 'site_created_from_blueprint', 'siteId' => $result->siteId],
		);
		self::assertSame(1, $auditCount);
	}

	public function testProvisionCorporateBlueprint(): void
	{
		$domain = 'bp-corp-'.bin2hex(random_bytes(3)).'.example.test';
		$result = $this->provisioner->provision('corporate', 'Test Corp', $domain, $this->actor(), activateRecommendedDefaults: false);
		$this->createdSiteIds[] = $result->siteId;

		self::assertSame(7, $result->importedCounts['Page'] ?? 0);
		self::assertSame(2, $result->importedCounts['CustomContentEntry'] ?? 0);
		self::assertSame(2, $result->importedCounts['ReusableBlock'] ?? 0);
	}

	public function testProvisionIntranetBlueprintEnablesIntranetConfig(): void
	{
		$domain = 'bp-intranet-'.bin2hex(random_bytes(3)).'.example.test';
		$result = $this->provisioner->provision('intranet', 'Test Intranet', $domain, $this->actor(), activateRecommendedDefaults: false);
		$this->createdSiteIds[] = $result->siteId;

		$this->entityManager->clear();
		$site = $this->entityManager->find(Site::class, $result->siteId);
		self::assertInstanceOf(Site::class, $site);
		$intranetConfig = IntranetSiteConfig::fromSite($site);
		self::assertTrue($intranetConfig->isIntranetMode());
		self::assertSame(IntranetSiteConfig::MODE_AUTHENTICATED, $intranetConfig->defaultAccessMode);
	}

	public function testProvisionStorefrontBlueprint(): void
	{
		$domain = 'bp-shop-'.bin2hex(random_bytes(3)).'.example.test';
		$result = $this->provisioner->provision('storefront', 'Test Shop', $domain, $this->actor(), activateRecommendedDefaults: false);
		$this->createdSiteIds[] = $result->siteId;

		self::assertSame(5, $result->importedCounts['Page'] ?? 0);
		self::assertSame(2, $result->importedCounts['CustomContentEntry'] ?? 0);
		self::assertSame(2, $result->importedCounts['ReusableBlock'] ?? 0);
	}

	public function testProvisionDocsPortalBlueprint(): void
	{
		$domain = 'bp-docs-'.bin2hex(random_bytes(3)).'.example.test';
		$result = $this->provisioner->provision('docs-portal', 'Test Docs', $domain, $this->actor(), activateRecommendedDefaults: false);
		$this->createdSiteIds[] = $result->siteId;

		self::assertSame(9, $result->importedCounts['Page'] ?? 0);
		self::assertSame(2, $result->importedCounts['CustomContentEntry'] ?? 0);
	}

	public function testRejectsDuplicateDomainWithTrailingDotAndCaseVariation(): void
	{
		$domain = 'bp-dup-'.bin2hex(random_bytes(3)).'.example.test';
		$result = $this->provisioner->provision('blog', 'Orig', $domain, $this->actor(), activateRecommendedDefaults: false);
		$this->createdSiteIds[] = $result->siteId;

		$this->expectException(\DomainException::class);
		$this->expectExceptionCode(409);
		$this->provisioner->provision('blog', 'Dup', strtoupper($domain).'.', $this->actor(), activateRecommendedDefaults: false);
	}

	public function testRejectsDisallowedPluginSlug(): void
	{
		$domain = 'bp-plug-'.bin2hex(random_bytes(3)).'.example.test';
		$this->expectException(\InvalidArgumentException::class);
		$this->provisioner->provision('blog', 'Plug Test', $domain, $this->actor(), pluginsToActivate: ['iikiti-storage-s3']);
	}

	public function testImportRecordDirectFailsClosed(): void
	{
		$invalidAsset = [
			'record' => ['type' => UploadedDigitalAsset::class, 'sourceId' => '1'],
			'sourceInstanceId' => '11111111-1111-4111-8111-111111111111',
			'sourceSiteId' => '1',
			'destinationSiteId' => '999999',
		];
		try {
			$this->importer->importRecordDirect($invalidAsset, $this->actorId ?? 1);
			self::fail('Expected UploadedDigitalAsset to be rejected.');
		} catch (\InvalidArgumentException) {
			self::addToAssertionCount(1);
		}

		$invalidCreator = [
			'record' => ['type' => Taxonomy::class, 'sourceId' => '1'],
			'sourceInstanceId' => '11111111-1111-4111-8111-111111111111',
			'sourceSiteId' => '1',
			'destinationSiteId' => '999999',
		];
		try {
			$this->importer->importRecordDirect($invalidCreator, '   ');
			self::fail('Expected whitespace creatorId to be rejected.');
		} catch (\InvalidArgumentException) {
			self::addToAssertionCount(1);
		}

		$mismatchedSite = [
			'record' => ['type' => Site::class, 'sourceId' => '999'],
			'sourceInstanceId' => '11111111-1111-4111-8111-111111111111',
			'sourceSiteId' => '1',
			'destinationSiteId' => '999999',
		];
		$this->expectException(\InvalidArgumentException::class);
		$this->importer->importRecordDirect($mismatchedSite, $this->actorId ?? 1);
	}

	private function actor(): User
	{
		$actor = $this->entityManager->find(User::class, $this->actorId);
		self::assertInstanceOf(User::class, $actor);

		return $actor;
	}

	private function cleanupSite(int $siteId): void
	{
		$objectIds = array_map('intval', $this->connection->fetchFirstColumn(
			$this->sql('SELECT id FROM objects WHERE site_id = :siteId'),
			['siteId' => $siteId],
		));
		foreach (['page_route_paths', 'custom_content_route_paths', 'taxonomy_slug_registry', 'taxonomy_term_slug_registry', 'content_type_slug_registry', 'navigation_menu_slug_registry', 'navigation_menu_location_registry'] as $table) {
			$this->connection->executeStatement($this->sql(sprintf('DELETE FROM %s WHERE site_id = :siteId', $table)), ['siteId' => $siteId]);
		}
		if ([] !== $objectIds) {
			$this->connection->executeStatement($this->sql('DELETE FROM object_taxonomy_terms WHERE object_id IN (:ids)'), ['ids' => $objectIds], ['ids' => ArrayParameterType::INTEGER]);
			$this->connection->executeStatement($this->sql('DELETE FROM object_properties WHERE object_id IN (:ids)'), ['ids' => $objectIds], ['ids' => ArrayParameterType::INTEGER]);
			$this->connection->executeStatement($this->sql('DELETE FROM content_revision_heads WHERE target_id IN (:ids)'), ['ids' => $objectIds], ['ids' => ArrayParameterType::INTEGER]);
		}
		$this->connection->executeStatement($this->sql('DELETE FROM content_revision_heads WHERE target_type = :siteHome AND target_id = :targetId'), ['siteHome' => 'site_home', 'targetId' => $siteId]);
		$this->connection->executeStatement($this->sql("DELETE FROM content_revisions WHERE kind = 'autosave' AND (site_id = :siteId OR (site_id = 0 AND target_type = :siteHome AND target_id = :targetId))"), ['siteId' => $siteId, 'siteHome' => 'site_home', 'targetId' => $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM site_transfer_table_row_map WHERE destination_site_id = :siteId'), ['siteId' => (string) $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM site_transfer_object_map WHERE destination_site_id = :siteId'), ['siteId' => (string) $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM object_lookup WHERE site_id = :siteId'), ['siteId' => $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM object_properties WHERE object_id = :siteId'), ['siteId' => $siteId]);
		$this->connection->executeStatement($this->sql('DELETE FROM object_lookup WHERE id = :siteId AND type = :siteType'), ['siteId' => $siteId, 'siteType' => 'site']);
	}

	private function sql(string $sql): string
	{
		return $this->tableNames->qualifySql($sql);
	}
}
