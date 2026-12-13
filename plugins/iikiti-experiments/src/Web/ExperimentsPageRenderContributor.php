<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\Experiments\Entity\ExperimentGoal;
use iikiti\Extension\Experiments\ExperimentsBundle;
use iikiti\Extension\Experiments\Repository\ExperimentRepository;
use iikiti\Extension\Experiments\Service\ExperimentConsentResolver;
use iikiti\Extension\Experiments\Service\PersonalizationRuleEvaluator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Contributes the visitor-agnostic `#iikiti-experiments-config` JSON block and
 * external ES module runtime script when active experiments exist for the site.
 *
 * Strictly preserves CDN edge caching and CSP hash mode:
 * - Never emits per-request consent booleans, visitor IDs, or gated variant payloads.
 * - Omits `salt` and variant weights for `requiresServerEval` experiments.
 * - Never calls RequestCacheTagCollector::markUncacheable().
 */
final readonly class ExperimentsPageRenderContributor implements PageRenderContributorInterface
{
	public function __construct(
		private ExperimentRepository $repository,
		private PersonalizationRuleEvaluator $ruleEvaluator,
		private ExperimentConsentResolver $consentResolver,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function contribute(
		Request $request,
		?Site $site,
		?DbObject $object,
		Template $template,
		bool $editorMode,
		array $state,
	): ?PageRenderContribution {
		if ($editorMode || !$site instanceof Site || null === $site->getId()) {
			return null;
		}
		if (null !== ($state['preview_context'] ?? null) || true === ($state['release_preview'] ?? false)) {
			return null;
		}

		$active = null !== $this->activationChecker ?
			$this->activationChecker->isActiveForSite(ExperimentsBundle::PLUGIN_SLUG, $site) :
			in_array(ExperimentsBundle::PLUGIN_SLUG, $site->getEnabledPlugins(), true);
		if (!$active) {
			return null;
		}

		$siteId = (int) $site->getId();
		$running = $this->repository->findRunningForSite($siteId);
		if ([] === $running) {
			return null;
		}

		$objectId = $object?->getId();
		$experimentConfigs = [];
		foreach ($running as $experiment) {
			$targetObjectId = $experiment->getTargetObjectId();
			if (null !== $targetObjectId && $targetObjectId !== $objectId) {
				continue;
			}

			$requiresServerEval = $this->ruleEvaluator->requiresServerEvaluation($experiment);
			$variants = [];
			foreach ($experiment->getVariants() as $variant) {
				$variantItem = [
					'key' => $variant->getVariantKey(),
					'isControl' => $variant->isControl(),
					'priority' => $variant->getPriority(),
				];
				if (!$requiresServerEval) {
					$variantItem['weightBps'] = $variant->getWeightBps();
					$variantItem['rules'] = $variant->getRulesJson();
				}
				$variants[] = $variantItem;
			}

			$ctaGoals = [];
			$pageViewGoals = [];
			foreach ($experiment->getGoals() as $goal) {
				$cfg = $goal->getConfigJson();
				if (ExperimentGoal::TYPE_CTA_CLICK === $goal->getGoalType()) {
					$ctaGoals[] = [
						'key' => $goal->getGoalKey(),
						'selector' => is_string($cfg['ctaSelector'] ?? null) ? $cfg['ctaSelector'] : '',
						'ctaKey' => is_string($cfg['ctaKey'] ?? null) ? $cfg['ctaKey'] : '',
					];
				} elseif (ExperimentGoal::TYPE_PAGE_VIEW === $goal->getGoalType()) {
					$pageViewGoals[] = [
						'key' => $goal->getGoalKey(),
						'targetPath' => is_string($cfg['targetPath'] ?? null) ? $cfg['targetPath'] : '',
					];
				}
			}

			$item = [
				'id' => $experiment->getId(),
				'slug' => $experiment->getSlug(),
				'kind' => $experiment->getKind(),
				'scope' => $experiment->getScope(),
				'deliveryMode' => $experiment->getDeliveryMode(),
				'exclusionGroup' => $experiment->getExclusionGroup(),
				'trafficAllocationBps' => $experiment->getTrafficAllocationBps(),
				'requiresServerEval' => $requiresServerEval,
				'variants' => $variants,
				'ctaGoals' => $ctaGoals,
				'pageViewGoals' => $pageViewGoals,
			];
			if (!$requiresServerEval) {
				$item['salt'] = $experiment->getBucketingSalt();
			}

			$experimentConfigs[] = $item;
		}

		if ([] === $experimentConfigs) {
			return null;
		}

		$config = [
			'siteId' => $siteId,
			'consentEnforced' => $this->consentResolver->isConsentEnforcedForSite($site),
			'endpoints' => [
				'evaluate' => '/_iikiti/experiments/evaluate',
				'beacon' => '/_iikiti/experiments/beacon',
				'pageVariant' => '/_iikiti/experiments/page-variant',
			],
			'experiments' => $experimentConfigs,
		];

		return new PageRenderContribution(
			headHtml: [
				'<script type="module" src="/plugin-assets/iikiti-experiments/dist/experiments-runtime.js"></script>',
			],
			jsonBlocks: [
				'iikiti-experiments-config' => $config,
			],
		);
	}
}
