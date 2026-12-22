<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;
use iikiti\CMS\Pipeline\Model\PipelineEdge;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineNode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Service\PipelineCatalogCache;
use iikiti\CMS\Pipeline\Service\PipelineManager;
use iikiti\CMS\Repository\Pipeline\PipelineRepository;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use iikiti\Extension\PopupsAndBanners\PopupsAndBannersBundle;

/**
 * Compiles a campaign's Quick Trigger configuration into a site-scoped `FRONTEND`
 * Visual Pipeline graph, detecting manual graph edits via `syncedGraphHash` so
 * Quick Trigger saves never silently overwrite custom graphs.
 */
final readonly class PopupPipelineSyncService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PipelineRepository $pipelineRepository,
		private PipelineManager $pipelineManager,
		private AuditRecorder $auditRecorder,
		private ?PipelineCatalogCache $catalogCache = null,
	) {
	}

	/**
	 * @return array{synced: bool, pipelineSlug: string|null, pipelineId: int|null, divergenceDetected: bool, errors: list<string>}
	 */
	public function syncQuickTrigger(PopupCampaign $campaign, ?int $actorUserId = null, bool $forceOverwrite = false): array
	{
		$siteId = (int) $campaign->getSiteId();
		$slug = $campaign->getSlug();
		if ('' === $slug) {
			return [
				'synced' => false,
				'pipelineSlug' => null,
				'pipelineId' => null,
				'divergenceDetected' => false,
				'errors' => ['Campaign slug is required before syncing a trigger pipeline.'],
			];
		}

		$pipelineSlug = $campaign->getPipelineSlug() ?? 'popup_'.preg_replace('/[^a-z0-9_-]/i', '_', strtolower($slug));
		$triggerConfig = $campaign->getTriggerConfig();
		$existing = $this->pipelineRepository->findOneBy(['siteId' => $siteId, 'slug' => $pipelineSlug]);

		// Guard against overwriting manually customized pipelines
		if (null !== $existing && !$forceOverwrite) {
			$currentVersionId = $existing->getCurrentVersionId();
			$currentVersion = null !== $currentVersionId ? $this->entityManager->find(PipelineVersion::class, $currentVersionId) : null;
			$storedHash = is_string($triggerConfig['syncedGraphHash'] ?? null) ? $triggerConfig['syncedGraphHash'] : null;
			if (null !== $currentVersion && null !== $storedHash && $currentVersion->getGraphHash() !== $storedHash) {
				$triggerConfig['pipelineManaged'] = true;
				$campaign->setTriggerConfig($triggerConfig);
				$this->entityManager->flush();

				return [
					'synced' => false,
					'pipelineSlug' => $pipelineSlug,
					'pipelineId' => $existing->getId(),
					'divergenceDetected' => true,
					'errors' => ['Linked pipeline was modified in the Visual Pipelines editor. Confirm overwrite or edit it directly there.'],
				];
			}
		}

		$graph = $this->buildGraph($campaign);

		if (null === $existing) {
			$existing = new Pipeline(
				siteId: $siteId,
				slug: $pipelineSlug,
				name: sprintf('Popup Trigger: %s', '' !== $campaign->getTitle() ? $campaign->getTitle() : $slug),
				executionMode: PipelineExecutionMode::FRONTEND->value,
				ownerPlugin: PopupsAndBannersBundle::PLUGIN_SLUG,
				category: 'Popups & Banners',
			);
			$existing->setEnabled((bool) $campaign->isPublished());
			$this->entityManager->persist($existing);
			$this->entityManager->flush();
		} else {
			$existing->setEnabled((bool) $campaign->isPublished());
		}

		$draftResult = $this->pipelineManager->saveDraft($existing, $graph, $actorUserId);
		if (!$draftResult->valid) {
			return [
				'synced' => false,
				'pipelineSlug' => $pipelineSlug,
				'pipelineId' => $existing->getId(),
				'divergenceDetected' => false,
				'errors' => array_map(static fn ($e): string => $e->message, $draftResult->errors),
			];
		}

		$this->pipelineManager->publishDraft($existing);

		$campaign->setPipelineSlug($pipelineSlug);
		$triggerConfig['syncedGraphHash'] = $draftResult->graphHash;
		$triggerConfig['pipelineManaged'] = false;
		$campaign->setTriggerConfig($triggerConfig);
		$this->entityManager->flush();
		$this->catalogCache?->invalidateAll();

		$this->auditRecorder->record(
			action: 'popup_pipeline_synced',
			objectType: 'PopupCampaign',
			objectId: (string) ($campaign->getId() ?? $slug),
			summary: sprintf('Synced Quick Trigger pipeline "%s" for popup "%s".', $pipelineSlug, $slug),
			siteId: $siteId > 0 ? $siteId : null,
		);

		return [
			'synced' => true,
			'pipelineSlug' => $pipelineSlug,
			'pipelineId' => $existing->getId(),
			'divergenceDetected' => false,
			'errors' => [],
		];
	}

	public function syncEnabledState(PopupCampaign $campaign, bool $enabled): void
	{
		$pipelineSlug = $campaign->getPipelineSlug();
		if (null === $pipelineSlug || '' === $pipelineSlug) {
			return;
		}

		$pipeline = $this->pipelineRepository->findOneBy([
			'siteId' => (int) $campaign->getSiteId(),
			'slug' => $pipelineSlug,
		]);
		if (null === $pipeline) {
			return;
		}

		if ($pipeline->isEnabled() !== $enabled) {
			$pipeline->setEnabled($enabled);
			$this->entityManager->flush();
			$this->catalogCache?->invalidateAll();
		}
	}

	public function disableOrDetachPipeline(PopupCampaign $campaign): void
	{
		$this->syncEnabledState($campaign, false);
	}

	/**
	 * Batch-load linked pipeline metadata for a list of campaigns in a single query.
	 *
	 * @param list<PopupCampaign> $campaigns
	 *
	 * @return array<string, array{id: int, slug: string, name: string, executionMode: string, enabled: bool}>
	 */
	public function describeLinkedPipelines(int $siteId, array $campaigns): array
	{
		$slugs = [];
		foreach ($campaigns as $campaign) {
			$slug = $campaign->getPipelineSlug();
			if (null !== $slug && '' !== $slug) {
				$slugs[] = $slug;
			}
		}
		$slugs = array_values(array_unique($slugs));
		if ([] === $slugs) {
			return [];
		}

		$pipelines = $this->pipelineRepository->findBy([
			'siteId' => $siteId,
			'slug' => $slugs,
		]);

		$bySlug = [];
		foreach ($pipelines as $pipeline) {
			if (null === $pipeline->getId()) {
				continue;
			}
			$bySlug[$pipeline->getSlug()] = [
				'id' => $pipeline->getId(),
				'slug' => $pipeline->getSlug(),
				'name' => $pipeline->getName(),
				'executionMode' => $pipeline->getExecutionMode(),
				'enabled' => $pipeline->isEnabled(),
			];
		}

		return $bySlug;
	}

	/**
	 * @return array{id: int, slug: string, name: string, executionMode: string, enabled: bool}|null
	 */
	public function describeLinkedPipeline(PopupCampaign $campaign): ?array
	{
		$pipelineSlug = $campaign->getPipelineSlug();
		if (null === $pipelineSlug || '' === $pipelineSlug) {
			return null;
		}

		$pipeline = $this->pipelineRepository->findOneBy([
			'siteId' => (int) $campaign->getSiteId(),
			'slug' => $pipelineSlug,
		]);
		if (null === $pipeline || null === $pipeline->getId()) {
			return null;
		}

		return [
			'id' => $pipeline->getId(),
			'slug' => $pipeline->getSlug(),
			'name' => $pipeline->getName(),
			'executionMode' => $pipeline->getExecutionMode(),
			'enabled' => $pipeline->isEnabled(),
		];
	}

	public function buildGraph(PopupCampaign $campaign): PipelineGraph
	{
		$cfg = $campaign->getTriggerConfig();
		$mode = is_string($cfg['mode'] ?? null) ? $cfg['mode'] : 'immediate';

		[$triggerKey, $triggerConfig, $sourceSocket] = match ($mode) {
			'scroll_depth' => [
				'frontend.page.scroll_depth',
				['percent' => max(1, min(100, (int) ($cfg['scrollPercent'] ?? 50)))],
				'percent',
			],
			'exit_intent' => ['frontend.exit_intent', [], 'timestamp'],
			'time_on_page' => [
				'frontend.page.time_on_page',
				['delaySeconds' => max(0, min(3600, (int) ($cfg['delaySeconds'] ?? 5)))],
				'seconds',
			],
			'element_visible' => [
				'frontend.element.visible',
				['selector' => is_string($cfg['selector'] ?? null) && '' !== trim($cfg['selector']) ? trim($cfg['selector']) : 'main'],
				'event',
			],
			'first_interaction' => ['frontend.user.first_interaction', [], 'timestamp'],
			default => ['frontend.page.loaded', [], 'url'],
		};

		$nodes = [
			new PipelineNode(
				id: 'trigger_1',
				key: $triggerKey,
				kind: PipelineNodeKind::TRIGGER,
				config: $triggerConfig,
				position: ['x' => 80, 'y' => 140],
			),
		];
		$edges = [];
		$prevNodeId = 'trigger_1';
		$prevSocket = $sourceSocket;

		if ($campaign->requiresMarketingConsent()) {
			$nodes[] = new PipelineNode(
				id: 'consent_1',
				key: 'core.condition.consent_check',
				kind: PipelineNodeKind::CONDITION,
				config: ['category' => 'marketing'],
				position: ['x' => 340, 'y' => 140],
			);
			$edges[] = new PipelineEdge(
				id: 'edge_1',
				sourceNodeId: $prevNodeId,
				sourceSocket: $prevSocket,
				targetNodeId: 'consent_1',
				targetSocket: 'in',
			);
			$prevNodeId = 'consent_1';
			$prevSocket = 'granted';
		}

		$nodes[] = new PipelineNode(
			id: 'action_show_1',
			key: 'popups.show',
			kind: PipelineNodeKind::ACTION,
			config: ['campaignSlug' => $campaign->getSlug()],
			position: ['x' => 620, 'y' => 140],
		);
		$edges[] = new PipelineEdge(
			id: 'edge_final',
			sourceNodeId: $prevNodeId,
			sourceSocket: $prevSocket,
			targetNodeId: 'action_show_1',
			targetSocket: 'in',
		);

		return new PipelineGraph(nodes: $nodes, edges: $edges);
	}
}
