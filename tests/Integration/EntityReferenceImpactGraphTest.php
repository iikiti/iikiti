<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use iikiti\CMS\Content\Reference\EntityImpactAnalyzer;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\EntityReferenceIndexer;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Content\Reference\PendingReferenceTriggerQueue;
use iikiti\CMS\Repository\EntityReferenceRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EntityReferenceImpactGraphTest extends KernelTestCase
{
	public function testRepositoryReplaceFindBrokenRestoreAndTenantIsolation(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var EntityReferenceRepository $repo */
		$repo = $container->get(EntityReferenceRepository::class);
		/** @var EntityImpactAnalyzer $analyzer */
		$analyzer = $container->get(EntityImpactAnalyzer::class);
		/** @var ImpactGuardService $guard */
		$guard = $container->get(ImpactGuardService::class);
		/** @var EntityReferenceIndexer $indexer */
		$indexer = $container->get(EntityReferenceIndexer::class);
		/** @var PendingReferenceTriggerQueue $queue */
		$queue = $container->get(PendingReferenceTriggerQueue::class);

		$siteA = 990001;
		$siteB = 990002;
		$sourceKey = 'test_integration_ref_graph';

		try {
			$repo->replaceSourceReferences('page', '991001', $sourceKey, $siteA, [
				[
					'targetType' => 'page',
					'targetId' => '992001',
					'targetKey' => '/target-a',
					'relationType' => 'link',
					'fieldPath' => 'dynamic_blocks.main.node[b1].link',
					'isDraft' => false,
					'isBroken' => false,
					'brokenReason' => null,
				],
			]);
			$repo->replaceSourceReferences('page', '991002', $sourceKey, $siteB, [
				[
					'targetType' => 'page',
					'targetId' => '992001',
					'targetKey' => '/target-a',
					'relationType' => 'link',
					'fieldPath' => 'dynamic_blocks.main.node[b2].link',
					'isDraft' => false,
					'isBroken' => false,
					'brokenReason' => null,
				],
			]);

			// Multi-tenant isolation: Site A sees only 1 inbound reference
			$reportA = $analyzer->analyze('page', '992001', 'delete', $siteA);
			self::assertSame(1, $reportA->liveCount);
			self::assertSame(1, $reportA->totalCount);
			self::assertTrue($reportA->blocking);

			// Global cross-site admin sees both Site A and Site B
			$reportAll = $analyzer->analyze('page', '992001', 'delete', 0, crossSiteAdmin: true);
			self::assertSame(2, $reportAll->totalCount);

			// ImpactGuardService throws 409 when live inbound references exist without force
			try {
				$guard->assertCanProceed('page', '992001', 'delete', $siteA, force: false);
				self::fail('Expected EntityImpactConflictException');
			} catch (EntityImpactConflictException $e) {
				self::assertSame(409, $e->getCode());
				self::assertSame('entity_in_use', $e->toResponsePayload()['code']);
			}

			// Batch counts reflect inbound reference
			$counts = $repo->batchCounts([['type' => 'page', 'id' => '992001']], $siteA);
			self::assertSame(1, $counts['page:992001']['usedByCount']);

			// Post-delete marking flags edge broken and enqueues trigger
			$queue->drain();
			$brokenCount = $indexer->markTargetBroken('page', '992001', $siteA, 'target_deleted');
			self::assertSame(1, $brokenCount);
			self::assertSame(1, $repo->countBroken($siteA, 'page', 'page', 'target_deleted'));
			$drained = $queue->drain();
			self::assertCount(1, $drained);
			self::assertSame('target_deleted', $drained[0]['brokenReason']);

			// Restore clears broken flag
			$restoredCount = $indexer->markTargetRestored('page', '992001', $siteA);
			self::assertSame(1, $restoredCount);
			self::assertSame(0, $repo->countBroken($siteA, 'page', 'page', 'target_deleted'));

			// markTargetKeyBroken only marks path-keyed link edges, NOT ID-based parent/menu_item edges
			$repo->replaceSourceReferences('page', '991003', $sourceKey, $siteA, [
				[
					'targetType' => 'page',
					'targetId' => '992001',
					'targetKey' => null,
					'relationType' => 'parent',
					'fieldPath' => 'page_parent_id',
					'isDraft' => false,
					'isBroken' => false,
					'brokenReason' => null,
				],
				[
					'targetType' => 'page',
					'targetId' => '992001',
					'targetKey' => 'old/path',
					'relationType' => 'link',
					'fieldPath' => 'dynamic_blocks.main.node[l1].link',
					'isDraft' => false,
					'isBroken' => false,
					'brokenReason' => null,
				],
			]);
			$pathBroken = $repo->markTargetKeyBroken('page', '/old/path', $siteA, 'path_changed');
			self::assertSame(1, $pathBroken);
			$outgoing = $repo->findOutgoing('page', '991003', brokenOnly: true, siteId: $siteA);
			self::assertCount(1, $outgoing);
			self::assertSame('link', $outgoing[0]['relation_type']);
			self::assertSame('path_changed', $outgoing[0]['broken_reason']);
		} finally {
			$repo->deleteAll($siteA);
			$repo->deleteAll($siteB);
			$queue->drain();
		}
	}
}
