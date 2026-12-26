<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Pipeline;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\RelatedContent\RelatedContentBundle;
use iikiti\Extension\RelatedContent\Service\CuratedLinksService;

/**
 * Pipeline action handler (`related_content.add_link`) that appends a curated
 * `related`, `goes_with`, or `exclude` link between two objects in the same site.
 *
 * Fails closed in async workers where `SiteRegistry` may be empty by resolving
 * the target `Site` directly from `SiteRepository` and verifying ID equality.
 */
final readonly class AddRelatedLinkActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private CuratedLinksService $curatedLinksService,
		private SiteRepository $siteRepository,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		if ($siteId <= 0) {
			return PipelineNodeResult::continue(['added' => false, 'reason' => 'invalid_site']);
		}

		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$site = null !== $currentSite && (int) $currentSite->getId() === $siteId ?
			$currentSite :
			$this->siteRepository->find($siteId);

		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(RelatedContentBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::continue(['added' => false, 'reason' => 'skipped_inactive']);
		}

		$sourceId = (int) ($context->inputs['source_object_id'] ?? $context->config['source_object_id'] ?? 0);
		$targetId = (int) ($context->inputs['target_object_id'] ?? $context->config['target_object_id'] ?? 0);
		$kind = strtolower(trim((string) ($context->inputs['relation_kind'] ?? $context->config['relation_kind'] ?? 'related')));

		if ($sourceId <= 0 || $targetId <= 0 || $sourceId === $targetId || !in_array($kind, CuratedLinksService::VALID_STORAGE_KINDS, true)) {
			return PipelineNodeResult::continue(['added' => false, 'reason' => 'invalid_input']);
		}

		$existing = $this->curatedLinksService->getLinkIds($siteId, $sourceId, $kind);
		if (in_array($targetId, $existing, true)) {
			return PipelineNodeResult::continue(['added' => false, 'reason' => 'already_exists']);
		}
		$existing[] = $targetId;

		try {
			$this->curatedLinksService->replaceLinks($siteId, $sourceId, $kind, $existing);

			return PipelineNodeResult::continue([
				'added' => true,
				'source_object_id' => $sourceId,
				'target_object_id' => $targetId,
				'relation_kind' => $kind,
			]);
		} catch (\Throwable) {
			return PipelineNodeResult::continue(['added' => false, 'reason' => 'validation_failed']);
		}
	}
}
