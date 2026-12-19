<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Export;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Export\Condition\ConditionTreeParser;
use iikiti\CMS\Export\Contract\ExportRequest;
use iikiti\CMS\Export\Provider\PagesExportProvider;
use iikiti\CMS\Export\Provider\UsersExportProvider;
use iikiti\CMS\Export\TabularExportFormat;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GlobalDataExportIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private DatabaseTableNameResolver $tables;
	private int $siteId = 1;
	/** @var list<int> */
	private array $createdObjectIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$this->em = self::getContainer()->get(EntityManagerInterface::class);
		$this->tables = self::getContainer()->get(DatabaseTableNameResolver::class);
	}

	protected function tearDown(): void
	{
		$conn = $this->em->getConnection();
		foreach ($this->createdObjectIds as $id) {
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id', $this->tables->resolve('object_properties')), ['id' => $id]);
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_identity')), ['id' => $id]);
		}
		parent::tearDown();
	}

	public function testPagesExportSupportsAllSelectedAndFilteredModes(): void
	{
		$suffix = bin2hex(random_bytes(4));
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$p1 = new Page();
		$p1->setSiteId($this->siteId);
		$p1->setCreatorId(0);
		$p1->setCreatedDate($now);
		$p1->setPagePath('/export-alpha-'.$suffix);
		$p1->setProperty('title', 'Export Alpha '.$suffix);
		$p1->setProperty('slug', 'export-alpha-'.$suffix);
		$p1->setIsPublished(true);
		$this->em->persist($p1);

		$p2 = new Page();
		$p2->setSiteId($this->siteId);
		$p2->setCreatorId(0);
		$p2->setCreatedDate($now);
		$p2->setPagePath('/export-beta-'.$suffix);
		$p2->setProperty('title', 'Export Beta '.$suffix);
		$p2->setProperty('slug', 'export-beta-'.$suffix);
		$p2->setIsPublished(false);
		$this->em->persist($p2);

		$this->em->flush();
		$id1 = (int) $p1->getId();
		$id2 = (int) $p2->getId();
		$this->createdObjectIds[] = $id1;
		$this->createdObjectIds[] = $id2;

		/** @var PagesExportProvider $provider */
		$provider = self::getContainer()->get(PagesExportProvider::class);
		/** @var ConditionTreeParser $parser */
		$parser = self::getContainer()->get(ConditionTreeParser::class);
		$def = $provider->getDatasets($this->siteId)[0];

		// Selected mode strictly scopes to site_id + selectedIds.
		$selected = $provider->export(new ExportRequest(
			datasetKey: PagesExportProvider::DATASET_KEY,
			siteId: $this->siteId,
			format: TabularExportFormat::Json,
			mode: ExportRequest::MODE_SELECTED,
			selectedIds: [$id1],
			columns: ['id', 'title', 'path', 'is_published'],
		));
		self::assertSame(1, $selected->rowCount);
		self::assertSame(['id', 'title', 'path', 'is_published'], $selected->columnKeys);
		self::assertSame($id1, $selected->rows[0][0]);
		self::assertSame('Export Alpha '.$suffix, $selected->rows[0][1]);
		self::assertTrue($selected->rows[0][3]);

		// Filtered mode with mixed property (`title`) + SQL (`is_published`) condition.
		$tree = $parser->parse([
			'combinator' => 'and',
			'items' => [
				['field' => 'title', 'operator' => 'contains', 'value' => 'Beta '.$suffix],
				['field' => 'is_published', 'operator' => 'eq', 'value' => false],
			],
		], $def);
		$filtered = $provider->export(new ExportRequest(
			datasetKey: PagesExportProvider::DATASET_KEY,
			siteId: $this->siteId,
			format: TabularExportFormat::Csv,
			mode: ExportRequest::MODE_FILTERED,
			conditions: $tree,
			columns: ['id', 'title'],
		));
		self::assertSame(1, $filtered->rowCount);
		self::assertSame($id2, $filtered->rows[0][0]);

		// Preview returns matching count without leaking extra columns.
		$preview = $provider->preview(new ExportRequest(
			datasetKey: PagesExportProvider::DATASET_KEY,
			siteId: $this->siteId,
			format: TabularExportFormat::Csv,
			mode: ExportRequest::MODE_SELECTED,
			selectedIds: [$id1, $id2],
			columns: ['id', 'title'],
		));
		self::assertSame(2, $preview->totalMatching);
		self::assertCount(2, $preview->sampleRows);
	}

	public function testUsersExportRunsCleanlyAndExcludesSensitiveFields(): void
	{
		/** @var UsersExportProvider $provider */
		$provider = self::getContainer()->get(UsersExportProvider::class);
		$def = $provider->getDatasets(0)[0];
		$keys = array_map(static fn ($f): string => $f->key, $def->fields);

		self::assertSame('ROLE_SUPER_ADMIN', $def->requiredPermission);
		self::assertContains('username', $keys);
		self::assertContains('emails', $keys);
		self::assertContains('account_status', $keys);
		self::assertNotContains('password', $keys);
		self::assertNotContains('password_hash', $keys);
		self::assertNotContains('mfa_secret', $keys);

		// Verifies no SQLSTATE[42703] on nonexistent o.user_username column.
		$result = $provider->export(new ExportRequest(
			datasetKey: UsersExportProvider::DATASET_KEY,
			siteId: 0,
			format: TabularExportFormat::Json,
			mode: ExportRequest::MODE_ALL,
			columns: ['id', 'username', 'emails', 'account_status'],
			limit: 5,
		));
		self::assertSame(['id', 'username', 'emails', 'account_status'], $result->columnKeys);
		self::assertLessThanOrEqual(5, $result->rowCount);
	}

	public function testDigitalAssetsExportUsesSiteGrantsAndExcludesOtherSites(): void
	{
		/** @var \iikiti\CMS\Export\Provider\DigitalAssetsExportProvider $provider */
		$provider = self::getContainer()->get(\iikiti\CMS\Export\Provider\DigitalAssetsExportProvider::class);
		$conn = $this->em->getConnection();
		$grantsTable = $this->tables->resolve('digital_asset_site_grants');

		// Find or ensure an asset exists without a grant to sentinel site 999999.
		$anyAssetId = $conn->fetchOne(
			sprintf('SELECT asset_id FROM %s WHERE site_id <> 999999 LIMIT 1', $grantsTable),
		);

		$result = $provider->export(new ExportRequest(
			datasetKey: \iikiti\CMS\Export\Provider\DigitalAssetsExportProvider::DATASET_KEY,
			siteId: 999999,
			format: TabularExportFormat::Json,
			mode: false !== $anyAssetId ? ExportRequest::MODE_SELECTED : ExportRequest::MODE_ALL,
			selectedIds: false !== $anyAssetId ? [(int) $anyAssetId] : [],
			columns: ['id', 'title', 'visibility'],
		));

		self::assertSame(0, $result->rowCount);
	}

	public function testAllRegisteredPluginProvidersExecuteWithoutSqlErrors(): void
	{
		$container = self::getContainer();
		$providerClasses = [
			[\iikiti\CMS\Export\Provider\TaxonomiesExportProvider::class, 'taxonomies'],
			[\iikiti\CMS\Export\Provider\TaxonomiesExportProvider::class, 'taxonomy_terms'],
			[\iikiti\Extension\Events\Export\EventBookingsExportProvider::class, 'event_bookings'],
			[\iikiti\Extension\EcommerceCatalog\Export\ProductsExportProvider::class, 'products'],
			[\iikiti\Extension\EcommerceCheckout\Export\OrdersExportProvider::class, 'orders'],
			[\iikiti\Extension\Forms\Export\FormSubmissionsExportProvider::class, 'form_submissions'],
			[\iikiti\Extension\Comments\Export\CommentsExportProvider::class, 'comments'],
		];

		foreach ($providerClasses as [$class, $datasetKey]) {
			/** @var \iikiti\CMS\Export\Contract\ExportDatasetProviderInterface $provider */
			$provider = $container->get($class);
			$preview = $provider->preview(new ExportRequest(
				datasetKey: $datasetKey,
				siteId: $this->siteId,
				format: TabularExportFormat::Json,
				mode: ExportRequest::MODE_ALL,
				limit: 3,
			), 3);
			self::assertGreaterThanOrEqual(0, $preview->totalMatching, $datasetKey);
			self::assertLessThanOrEqual(3, count($preview->sampleRows), $datasetKey);
		}
	}
}
