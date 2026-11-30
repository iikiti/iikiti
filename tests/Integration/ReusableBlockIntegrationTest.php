<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Content\Revision\RevisionManager;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;
use iikiti\CMS\Tests\Support\TestPartitionManager;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use iikiti\CMS\Web\BlockEditor\Reusable\ReusableBlockService;
use iikiti\CMS\Web\BlockEditor\Reusable\ReusableBlockUsageIndexer;
use iikiti\CMS\Web\BlockEditor\Reusable\SyncedComponentResolver;
use iikiti\CMS\Web\BlockEditor\Reusable\SyncedComponentTreeValidator;
use iikiti\CMS\Web\BlockEditor\Workflow\DraftPublishWorkflow;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ReusableBlockIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $entityManager;
	private Connection $connection;
	private DatabaseTableNameResolver $tables;
	/** @var list<int> */
	private array $createdIds = [];
	/** @var list<int> */
	private array $createdSiteIds = [];

	protected function setUp(): void
	{
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		self::bootKernel();
		$this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
		$this->connection = $this->entityManager->getConnection();
		$this->tables = self::getContainer()->get(DatabaseTableNameResolver::class);
		self::getContainer()->get(PublishedContentContext::class)->reset();
	}

	protected function tearDown(): void
	{
		self::getContainer()->get(PublishedContentContext::class)->reset();
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		if ([] !== $this->createdIds) {
			$idList = implode(',', array_map('intval', $this->createdIds));
			$strIdList = implode(',', array_map(static fn (int $id): string => "'".$id."'", $this->createdIds));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE target_id IN (%s)', $this->tables->resolve('content_revision_heads'), $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE reusable_block_id IN (%s) OR context_id IN (%s)', $this->tables->resolve('reusable_block_usages'), $idList, $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE subject_id IN (%s) OR site_id IN (%s)', $this->tables->resolve('workflow_instances'), $strIdList, $idList));
			$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id IN (%s)', $this->tables->resolve('content_publishing_states'), $idList));
			foreach (array_reverse($this->createdIds) as $id) {
				$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id', $this->tables->resolve('object_properties')), ['id' => $id]);
				$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_lookup')), ['id' => $id]);
			}
		}
		if ([] !== $this->createdSiteIds) {
			TestPartitionManager::dropSitePartitions($this->connection, $this->tables, $this->createdSiteIds);
		}
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testCreateAndRenderSyncedComponentPropagatesEditsAndRespectsSiteIsolation(): void
	{
		$service = self::getContainer()->get(ReusableBlockService::class);
		$renderer = self::getContainer()->get(BlockRenderer::class);
		$resolver = self::getContainer()->get(SyncedComponentResolver::class);
		$usages = self::getContainer()->get(ReusableBlockUsageRepository::class);
		$indexer = self::getContainer()->get(ReusableBlockUsageIndexer::class);
		$site1 = $this->createSite();
		$site2 = $this->createSite();
		$user = $this->createUser($site1, ['ROLE_ADMIN']);

		$component = $service->createFromSubtree(
			title: 'CTA Banner',
			kind: ReusableBlock::KIND_SYNCED,
			nodeOrNodes: [
				'id' => 'blk_cta',
				'type' => 'heading',
				'content' => ['text' => 'Original CTA', 'level' => 2],
			],
			siteId: $site1,
			actor: $user,
			category: 'marketing',
			description: null,
			publish: true,
		);
		$componentId = (int) $component->getId();
		$this->createdIds[] = $componentId;
		$this->entityManager->refresh($component);

		self::assertSame(ReusableBlock::KIND_SYNCED, $component->getKind());
		// Approval workflow is active in the test DB, so initial creation stays in draft until approved and published.
		self::assertFalse($component->isPublished());
		$this->publishReusableBlockViaWorkflow($componentId, $user);
		$this->entityManager->refresh($component);
		self::assertTrue($component->isPublished());

		$page = $this->createPage($site1, [
			'main' => [[
				'id' => 'blk_wrap',
				'type' => 'container',
				'children' => [[
					'id' => 'blk_ref',
					'type' => 'synced_component',
					'content' => ['componentId' => $componentId],
				]],
			]],
		]);
		$indexer->reindexContext('page', (int) $page->getId());

		self::assertSame(1, $usages->countDistinctContextsByBlockIds([$componentId])[$componentId] ?? 0);

		$liveContext = new BlockRenderContext(editorMode: false, object: $page);
		$html = $renderer->renderRegionTree($page->getProperties()->get('dynamic_blocks')?->getValue()['main'] ?? [], $liveContext);
		self::assertStringContainsString('Original CTA', $html);

		// Edit the master component and republish; page render reflects update immediately.
		$updatedTree = [
			'main' => [[
				'id' => 'blk_cta_wrap',
				'type' => 'container',
				'children' => [[
					'id' => 'blk_cta',
					'type' => 'heading',
					'content' => ['text' => 'Updated CTA Everywhere', 'level' => 2],
				]],
			]],
		];
		$component->setBlocks($updatedTree);
		$component->setBlocksDraft($updatedTree);
		$this->entityManager->flush();

		$htmlAfter = $renderer->renderRegionTree($page->getProperties()->get('dynamic_blocks')?->getValue()['main'] ?? [], $liveContext);
		self::assertStringContainsString('Updated CTA Everywhere', $htmlAfter);

		// Cross-site isolation: site 2 cannot resolve site 1's component, but can resolve global (site 0) in editor mode.
		$otherPage = $this->createPage($site2, []);
		$otherSiteContext = new BlockRenderContext(editorMode: false, object: $otherPage);
		$prefetchedOther = $resolver->prefetchForNodes([['id' => 'r1', 'type' => 'synced_component', 'content' => ['componentId' => $componentId]]], $otherSiteContext);
		self::assertNull($prefetchedOther->prefetchedSyncedComponents[$componentId] ?? null);

		$global = $service->createFromSubtree(
			title: 'Global Footer',
			kind: ReusableBlock::KIND_SYNCED,
			nodeOrNodes: ['id' => 'blk_g', 'type' => 'heading', 'content' => ['text' => 'Global Text', 'level' => 3]],
			siteId: 0,
			actor: $user,
			publish: false,
		);
		$globalId = (int) $global->getId();
		$this->createdIds[] = $globalId;

		$otherEditorContext = new BlockRenderContext(editorMode: true, object: $otherPage);
		$prefetchedGlobal = $resolver->prefetchForNodes([['id' => 'r2', 'type' => 'synced_component', 'content' => ['componentId' => $globalId]]], $otherEditorContext);
		self::assertIsArray($prefetchedGlobal->prefetchedSyncedComponents[$globalId] ?? null);
	}

	public function testCycleDetectionRejectsDirectAndTransitiveCycles(): void
	{
		$service = self::getContainer()->get(ReusableBlockService::class);
		$validator = self::getContainer()->get(SyncedComponentTreeValidator::class);
		$indexer = self::getContainer()->get(ReusableBlockUsageIndexer::class);
		$user = $this->createUser(1, ['ROLE_ADMIN']);

		$compA = $service->createFromSubtree('Comp A', ReusableBlock::KIND_SYNCED, ['id' => 'hA', 'type' => 'heading', 'content' => ['text' => 'A']], 1, $user, publish: true);
		$compB = $service->createFromSubtree('Comp B', ReusableBlock::KIND_SYNCED, ['id' => 'hB', 'type' => 'heading', 'content' => ['text' => 'B']], 1, $user, publish: true);
		$idA = (int) $compA->getId();
		$idB = (int) $compB->getId();
		$this->createdIds[] = $idA;
		$this->createdIds[] = $idB;

		// Self-reference A -> A
		$selfViolation = $validator->validateForContext([
			'main' => [['id' => 'c1', 'type' => 'container', 'children' => [['id' => 's1', 'type' => 'synced_component', 'content' => ['componentId' => $idA]]]]],
		], 'reusable_block', $idA, 1);
		self::assertNotNull($selfViolation);

		// A -> B is valid
		$treeAWithB = ['main' => [['id' => 'c1', 'type' => 'container', 'children' => [['id' => 's1', 'type' => 'synced_component', 'content' => ['componentId' => $idB]]]]]];
		self::assertNull($validator->validateForContext($treeAWithB, 'reusable_block', $idA, 1));
		$compA->setBlocksDraft($treeAWithB);
		$compA->setBlocks($treeAWithB);
		$this->entityManager->flush();
		$indexer->reindexContext('reusable_block', $idA);

		// Now B -> A creates a transitive cycle and must be rejected
		$transitiveViolation = $validator->validateForContext([
			'main' => [['id' => 'c2', 'type' => 'container', 'children' => [['id' => 's2', 'type' => 'synced_component', 'content' => ['componentId' => $idA]]]]],
		], 'reusable_block', $idB, 1);
		self::assertNotNull($transitiveViolation);
	}

	public function testRevisionsAndRestoreForReusableBlock(): void
	{
		$service = self::getContainer()->get(ReusableBlockService::class);
		$revisions = self::getContainer()->get(RevisionManager::class);
		$user = $this->createUser(1, ['ROLE_ADMIN']);

		$pattern = $service->createFromSubtree('Hero Pattern', ReusableBlock::KIND_PATTERN, ['id' => 'h1', 'type' => 'heading', 'content' => ['text' => 'V1']], 1, $user, publish: true);
		$id = (int) $pattern->getId();
		$this->createdIds[] = $id;

		$rev1 = $revisions->createCheckpoint('reusable_block', $id, $user, 'v1');
		$revNum = (int) $rev1['revision']['revisionNumber'];

		$pattern->setBlocksDraft(['main' => [['id' => 'c1', 'type' => 'container', 'children' => [['id' => 'h1', 'type' => 'heading', 'content' => ['text' => 'V2']]]]]]);
		$this->entityManager->flush();

		$restored = $revisions->restore('reusable_block', $id, $revNum, $user, RestoreScope::Blocks, 'revert');
		self::assertTrue($restored['ok']);
		$this->entityManager->clear();
		$reloaded = self::getContainer()->get(ReusableBlockRepository::class)->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		self::assertSame('V1', $reloaded?->getBlocksDraft()['main'][0]['children'][0]['content']['text'] ?? null);
	}

	/** @param list<string> $roles */
	private function createUser(int $siteId, array $roles): User
	{
		$u = new User();
		$u->setSiteId($siteId);
		$u->setCreatorId(0);
		$u->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$u->setProperties(new ArrayCollection());
		$u->setProperty('username', 'rb-user-'.bin2hex(random_bytes(4)));
		$u->setProperty('emails', ['rb-'.bin2hex(random_bytes(4)).'@example.com']);
		$u->setProperty('password', '!invalid');
		$u->setProperty('roles', [$siteId => $roles, 0 => ['ROLE_SUPER_ADMIN']]);
		$this->entityManager->persist($u);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $u->getId();

		return $u;
	}

	/** @param array<string,mixed> $blocks */
	private function createPage(int $siteId, array $blocks): Page
	{
		$p = new Page();
		$p->setSiteId($siteId);
		$p->setCreatorId(0);
		$p->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$p->setProperties(new ArrayCollection());
		$p->setProperty('title', 'RB Test Page');
		$p->setProperty('slug', 'rb-test-'.bin2hex(random_bytes(4)));
		$p->setIsPublished(true);
		$p->setProperty('dynamic_blocks', $blocks);
		$p->setProperty('dynamic_blocks_draft', $blocks);
		$this->entityManager->persist($p);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $p->getId();

		return $p;
	}

	private function createSite(): int
	{
		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$site->setProperties(new ArrayCollection());
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, 'rb-site-'.bin2hex(random_bytes(4)).'.example.test');
		$this->entityManager->persist($site);
		$this->entityManager->flush();
		$siteId = (int) $site->getId();
		$this->createdIds[] = $siteId;
		$this->createdSiteIds[] = $siteId;

		return $siteId;
	}

	private function publishReusableBlockViaWorkflow(int $blockId, User $actor): void
	{
		$publishing = self::getContainer()->get(ContentPublishingManager::class);
		$workflow = self::getContainer()->get(DraftPublishWorkflow::class);
		$publishing->applyTransition('reusable_block', $blockId, 'submit_for_review', [], $actor);
		$publishing->applyTransition('reusable_block', $blockId, 'approve', [], $actor);
		$publishing->applyTransition('reusable_block', $blockId, 'publish_now', [], $actor);
		$result = $workflow->publish('reusable_block', $blockId, $actor);
		self::assertTrue($result['ok'] ?? false, (string) ($result['error'] ?? 'Failed to publish reusable block via workflow'));
	}
}
