<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\SchemaEvolution\ContentTypeSchemaEvolutionService;
use iikiti\CMS\Content\SchemaEvolution\ContentTypeSchemaLockedException;
use iikiti\CMS\Content\SchemaEvolution\SchemaBackupPruneBatchHandler;
use iikiti\CMS\Content\SchemaEvolution\SchemaMigrationExecutor;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Mcp\McpApiEndpointCatalog;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ContentTypeSchemaEvolutionIntegrationTest extends KernelTestCase
{
	public function testDryRunRenameCoerceBackfillDeprecateDropRestoreAndWriteLock(): void
	{
		self::bootKernel();
		$container = static::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var ContentTypeSchemaEvolutionService $service */
		$service = $container->get(ContentTypeSchemaEvolutionService::class);
		/** @var SchemaMigrationExecutor $executor */
		$executor = $container->get(SchemaMigrationExecutor::class);
		/** @var SchemaBackupPruneBatchHandler $pruner */
		$pruner = $container->get(SchemaBackupPruneBatchHandler::class);

		$site = $em->getRepository(Site::class)->findOneBy([]);
		$siteId = $site instanceof Site ? (int) $site->getId() : 1;
		$slug = 'ev_'.bin2hex(random_bytes(4));

		$ct = new ContentTypeDefinition();
		$ct->setProperties(new ArrayCollection());
		$ct->setSiteId($siteId);
		$ct->setCreatorId(1);
		$ct->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$ct->setSlug($slug);
		$ct->setLabel('Event');
		$ct->setPluralLabel('Events');
		$ct->setHasPublicRoutes(false);
		$ct->setIsPublishableType(false);
		$ct->setSchemaVersion(1);
		$ct->setFieldSchema([
			['name' => 'price_str', 'label' => 'Price', 'type' => 'text', 'required' => false, 'localized' => false, 'searchable' => false, 'filterable' => false, 'sortable' => false, 'options' => [], 'pattern' => null, 'min' => null, 'max' => null, 'deprecated' => false, 'deprecatedInVersion' => null],
			['name' => 'old_code', 'label' => 'Code', 'type' => 'text', 'required' => false, 'localized' => false, 'searchable' => false, 'filterable' => false, 'sortable' => false, 'options' => [], 'pattern' => null, 'min' => null, 'max' => null, 'deprecated' => false, 'deprecatedInVersion' => null],
		]);
		$em->persist($ct);

		$entry = new CustomContentEntry();
		$entry->setProperties(new ArrayCollection());
		$entry->setSiteId($siteId);
		$entry->setCreatorId(1);
		$entry->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$entry->setContentTypeSlug($slug);
		$entry->setSlug('item-1');
		$entry->setTitle('Item 1');
		$entry->setProperty('price_str', '42.5');
		$entry->setProperty('old_code', 'ABC');
		$em->persist($entry);
		$em->flush();

		$ctId = (int) $ct->getId();
		$entryId = (int) $entry->getId();

		try {
			// 1. Dry-run rename + coerce + backfill
			$proposed = [
				['name' => 'price_str', 'type' => 'number', 'required' => false],
				['name' => 'sku_code', 'type' => 'text', 'required' => false],
				['name' => 'currency', 'type' => 'text', 'required' => true],
			];
			$ops = [
				['type' => 'coerce', 'field' => 'price_str', 'toType' => 'number', 'onFailure' => 'abort'],
				['type' => 'rename', 'from' => 'old_code', 'to' => 'sku_code'],
				['type' => 'backfill', 'field' => 'currency', 'value' => 'USD', 'when' => 'empty'],
			];

			$report = $service->dryRun($ct, $proposed, $ops, 1, 1);
			self::assertSame(1, $report->totalEntries);
			self::assertTrue($report->requiresConfirmation);
			self::assertNotNull($report->impactToken);

			// 2. Fail-closed apply without token returns confirmation_required
			$blocked = $service->apply($ct, $proposed, $ops, 1, null, 1);
			self::assertSame('confirmation_required', $blocked['mode']);

			// 3. Apply with valid token succeeds synchronously
			$applied = $service->apply($ct, $proposed, $ops, 1, $report->impactToken, 1);
			self::assertSame('sync', $applied['mode']);
			$run = $applied['run'] ?? [];
			$runId = (int) ($run['runId'] ?? 0);
			self::assertSame(2, $run['schemaVersion'] ?? null);

			// Verify entry values were transformed & backfilled
			$reloadedEntry = $em->find(CustomContentEntry::class, $entryId);
			self::assertInstanceOf(CustomContentEntry::class, $reloadedEntry);
			self::assertSame(42.5, $reloadedEntry->getProperties()->get('price_str')?->getValue());
			self::assertNull($reloadedEntry->getProperties()->get('old_code'));
			self::assertSame('ABC', $reloadedEntry->getProperties()->get('sku_code')?->getValue());
			self::assertSame('USD', $reloadedEntry->getProperties()->get('currency')?->getValue());

			// 4. Write-lock guard blocks non-transactional ORM flush with 423 while a run is active
			$ct = $em->find(ContentTypeDefinition::class, $ctId);
			self::assertInstanceOf(ContentTypeDefinition::class, $ct);
			$lockRunId = $executor->startRun($ct, $ct->getFieldSchema(), [], 1);
			try {
				$reloadedEntry->setTitle('Should Be Blocked');
				$em->flush();
				self::fail('Expected ContentTypeSchemaLockedException on flush while migration lock is active.');
			} catch (ContentTypeSchemaLockedException $e) {
				self::assertSame(423, $e->getStatusCode());
				self::assertSame($lockRunId, $e->activeRunId);
			} finally {
				$executor->unlock($ct, 1);
			}

			// 5. Cancel on a COMPLETED run must fail with DomainException and preserve backups
			try {
				$service->cancel($ct, $runId, 1);
				self::fail('Expected DomainException when cancelling a completed run.');
			} catch (\DomainException $e) {
				self::assertStringContainsString('not active', $e->getMessage());
			}

			// 6. Restore requires confirmation token first, then reverses coerce, rename, and deletes backfilled row (`existed_before = false`)
			$ct = $em->find(ContentTypeDefinition::class, $ctId);
			self::assertInstanceOf(ContentTypeDefinition::class, $ct);
			$restorePreview = $service->restore($ct, $runId, 1);
			self::assertSame('confirmation_required', $restorePreview['mode']);
			self::assertArrayHasKey('modifiedSinceRun', $restorePreview);
			self::assertNotEmpty($restorePreview['impactToken']);

			$restored = $service->restore($ct, $runId, 1, 'user', (string) $restorePreview['impactToken']);
			self::assertSame('restored', $restored['mode']);
			self::assertSame(3, $restored['schemaVersion']);

			$afterRestore = $em->find(CustomContentEntry::class, $entryId);
			self::assertInstanceOf(CustomContentEntry::class, $afterRestore);
			self::assertSame('42.5', $afterRestore->getProperties()->get('price_str')?->getValue());
			self::assertSame('ABC', $afterRestore->getProperties()->get('old_code')?->getValue());
			self::assertNull($afterRestore->getProperties()->get('sku_code'));
			self::assertNull($afterRestore->getProperties()->get('currency'));

			// 7. Prune with 30-day cutoff (fresh runs should not be pruned)
			self::assertSame(0, $pruner->pruneOlderThan(30));
		} finally {
			// Clean up test rows
			$em->clear();
			$eDel = $em->find(CustomContentEntry::class, $entryId);
			if (null !== $eDel) {
				$em->remove($eDel);
			}
			$cDel = $em->find(ContentTypeDefinition::class, $ctId);
			if (null !== $cDel) {
				$em->remove($cDel);
			}
			$em->flush();
		}
	}

	public function testOnFailureNullAndDeprecateThenDrop(): void
	{
		self::bootKernel();
		$container = static::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var ContentTypeSchemaEvolutionService $service */
		$service = $container->get(ContentTypeSchemaEvolutionService::class);

		$site = $em->getRepository(Site::class)->findOneBy([]);
		$siteId = $site instanceof Site ? (int) $site->getId() : 1;
		$slug = 'evn_'.bin2hex(random_bytes(4));

		$ct = new ContentTypeDefinition();
		$ct->setProperties(new ArrayCollection());
		$ct->setSiteId($siteId);
		$ct->setCreatorId(1);
		$ct->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$ct->setSlug($slug);
		$ct->setLabel('NullTest');
		$ct->setPluralLabel('NullTests');
		$ct->setHasPublicRoutes(false);
		$ct->setIsPublishableType(false);
		$ct->setSchemaVersion(1);
		$ct->setFieldSchema([
			['name' => 'price_str', 'label' => 'Price', 'type' => 'text', 'required' => false, 'localized' => false, 'searchable' => false, 'filterable' => false, 'sortable' => false, 'options' => [], 'pattern' => null, 'min' => null, 'max' => null, 'deprecated' => false, 'deprecatedInVersion' => null],
			['name' => 'old_code', 'label' => 'Code', 'type' => 'text', 'required' => false, 'localized' => false, 'searchable' => false, 'filterable' => false, 'sortable' => false, 'options' => [], 'pattern' => null, 'min' => null, 'max' => null, 'deprecated' => false, 'deprecatedInVersion' => null],
		]);
		$em->persist($ct);

		$entry = new CustomContentEntry();
		$entry->setProperties(new ArrayCollection());
		$entry->setSiteId($siteId);
		$entry->setCreatorId(1);
		$entry->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$entry->setContentTypeSlug($slug);
		$entry->setSlug('item-n1');
		$entry->setTitle('Item N1');
		$entry->setProperty('price_str', 'not-a-number');
		$entry->setProperty('old_code', 'OLD');
		$em->persist($entry);
		$em->flush();

		$ctId = (int) $ct->getId();
		$entryId = (int) $entry->getId();

		try {
			// Coerce with onFailure=null writes JSON 'null' into NOT NULL object_properties.value cleanly + deprecate
			$nullCoerceFields = [
				['name' => 'price_str', 'type' => 'number', 'required' => false],
				['name' => 'old_code', 'type' => 'text', 'required' => false, 'deprecated' => true],
			];
			$nullCoerceOps = [
				['type' => 'coerce', 'field' => 'price_str', 'toType' => 'number', 'onFailure' => 'null'],
				['type' => 'deprecate', 'field' => 'old_code'],
			];
			$repNull = $service->dryRun($ct, $nullCoerceFields, $nullCoerceOps, 1, 1);
			$appliedNull = $service->apply($ct, $nullCoerceFields, $nullCoerceOps, 1, $repNull->impactToken, 1);
			self::assertSame('sync', $appliedNull['mode']);
			$afterNull = $em->find(CustomContentEntry::class, $entryId);
			self::assertInstanceOf(CustomContentEntry::class, $afterNull);
			self::assertNull($afterNull->getProperties()->get('price_str')?->getValue());

			// Drop previously deprecated field (v2 -> v3) with bypassGracePeriod succeeds
			$ct = $em->find(ContentTypeDefinition::class, $ctId);
			self::assertInstanceOf(ContentTypeDefinition::class, $ct);
			$dropFields = [['name' => 'price_str', 'type' => 'number', 'required' => false]];
			$dropOps = [['type' => 'drop', 'field' => 'old_code', 'bypassGracePeriod' => true]];
			$repDrop = $service->dryRun($ct, $dropFields, $dropOps, 1, 2);
			$appliedDrop = $service->apply($ct, $dropFields, $dropOps, 2, $repDrop->impactToken, 1);
			self::assertSame('sync', $appliedDrop['mode']);
			$afterDrop = $em->find(CustomContentEntry::class, $entryId);
			self::assertInstanceOf(CustomContentEntry::class, $afterDrop);
			self::assertNull($afterDrop->getProperties()->get('old_code'));
		} finally {
			$em->clear();
			$eDel = $em->find(CustomContentEntry::class, $entryId);
			if (null !== $eDel) {
				$em->remove($eDel);
			}
			$cDel = $em->find(ContentTypeDefinition::class, $ctId);
			if (null !== $cDel) {
				$em->remove($cDel);
			}
			$em->flush();
		}
	}

	public function testOnFailureKeepCreatesShadowFieldAndRestoresCleanly(): void
	{
		self::bootKernel();
		$container = static::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var ContentTypeSchemaEvolutionService $service */
		$service = $container->get(ContentTypeSchemaEvolutionService::class);

		$site = $em->getRepository(Site::class)->findOneBy([]);
		$siteId = $site instanceof Site ? (int) $site->getId() : 1;
		$slug = 'evk_'.bin2hex(random_bytes(4));

		$ct = new ContentTypeDefinition();
		$ct->setProperties(new ArrayCollection());
		$ct->setSiteId($siteId);
		$ct->setCreatorId(1);
		$ct->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$ct->setSlug($slug);
		$ct->setLabel('KeepTest');
		$ct->setPluralLabel('KeepTests');
		$ct->setHasPublicRoutes(false);
		$ct->setIsPublishableType(false);
		$ct->setSchemaVersion(1);
		$ct->setFieldSchema([
			['name' => 'qty', 'label' => 'Qty', 'type' => 'text', 'required' => false, 'localized' => false, 'searchable' => false, 'filterable' => false, 'sortable' => false, 'options' => [], 'pattern' => null, 'min' => null, 'max' => null, 'deprecated' => false, 'deprecatedInVersion' => null, 'deprecatedAt' => null],
		]);
		$em->persist($ct);

		$entry = new CustomContentEntry();
		$entry->setProperties(new ArrayCollection());
		$entry->setSiteId($siteId);
		$entry->setCreatorId(1);
		$entry->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$entry->setContentTypeSlug($slug);
		$entry->setSlug('item-k1');
		$entry->setTitle('Item K1');
		$entry->setProperty('qty', 'approx ten');
		$em->persist($entry);
		$em->flush();

		$ctId = (int) $ct->getId();
		$entryId = (int) $entry->getId();

		try {
			$proposed = [['name' => 'qty', 'type' => 'number', 'required' => false]];
			$ops = [['type' => 'coerce', 'field' => 'qty', 'toType' => 'number', 'onFailure' => 'keep']];
			$report = $service->dryRun($ct, $proposed, $ops, 1, 1);
			$applied = $service->apply($ct, $proposed, $ops, 1, $report->impactToken, 1);
			self::assertSame('sync', $applied['mode']);
			$runId = (int) ($applied['run']['runId'] ?? 0);

			$after = $em->find(CustomContentEntry::class, $entryId);
			self::assertInstanceOf(CustomContentEntry::class, $after);
			self::assertNull($after->getProperties()->get('qty')?->getValue());
			self::assertSame('approx ten', $after->getProperties()->get('qty__legacy')?->getValue());

			// Restore deletes shadow property and restores original string value
			$ct = $em->find(ContentTypeDefinition::class, $ctId);
			self::assertInstanceOf(ContentTypeDefinition::class, $ct);
			$prev = $service->restore($ct, $runId, 1);
			$restored = $service->restore($ct, $runId, 1, 'user', (string) $prev['impactToken']);
			self::assertSame('restored', $restored['mode']);

			$afterRestore = $em->find(CustomContentEntry::class, $entryId);
			self::assertInstanceOf(CustomContentEntry::class, $afterRestore);
			self::assertSame('approx ten', $afterRestore->getProperties()->get('qty')?->getValue());
			self::assertNull($afterRestore->getProperties()->get('qty__legacy'));
		} finally {
			$em->clear();
			$eDel = $em->find(CustomContentEntry::class, $entryId);
			if (null !== $eDel) {
				$em->remove($eDel);
			}
			$cDel = $em->find(ContentTypeDefinition::class, $ctId);
			if (null !== $cDel) {
				$em->remove($cDel);
			}
			$em->flush();
		}
	}

	public function testMcpCatalogAutoExposesSchemaEvolutionRoutes(): void
	{
		self::bootKernel();
		/** @var McpApiEndpointCatalog $catalog */
		$catalog = static::getContainer()->get(McpApiEndpointCatalog::class);
		$paths = array_map(static fn ($e): string => $e->path, $catalog->all());

		self::assertContains('/api/admin/content-types/{id}/schema/dry-run', $paths);
		self::assertContains('/api/admin/content-types/{id}/schema/check', $paths);
		self::assertContains('/api/admin/content-types/{id}/schema-migrations', $paths);
		self::assertContains('/api/admin/content-types/{id}/schema-migrations/{runId}/restore', $paths);
	}
}
