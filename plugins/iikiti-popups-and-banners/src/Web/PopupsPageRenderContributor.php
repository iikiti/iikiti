<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Web;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use iikiti\Extension\PopupsAndBanners\PopupsAndBannersBundle;
use iikiti\Extension\PopupsAndBanners\Repository\PopupCampaignRepository;
use iikiti\Extension\PopupsAndBanners\Service\PopupContentRenderer;
use iikiti\Extension\PopupsAndBanners\Service\PopupTargetingEvaluator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Contributes visitor-agnostic `#iikiti-popups-config` JSON payload, stylesheet,
 * and module runtime script when active popup campaigns exist for the site.
 *
 * Edge-cache & CSP-hash safe:
 * - Never calls markUncacheable().
 * - Never embeds visitor consent booleans, user IDs, or server-gated content.
 * - Never inlines campaigns containing `<iframe>` embeds (forces lazy `private, no-store` fetch).
 * - Tags every emitted campaign + listing tag + caps max-age for scheduled `endAt`.
 */
final readonly class PopupsPageRenderContributor implements PageRenderContributorInterface
{
	public function __construct(
		private PopupCampaignRepository $repository,
		private PopupTargetingEvaluator $targetingEvaluator,
		private PopupContentRenderer $contentRenderer,
		private ?PluginActivationChecker $activationChecker = null,
		private ?RequestCacheTagCollector $cacheTagCollector = null,
		private ?ProfilerTimer $profilerTimer = null,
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
		$work = function () use ($request, $site, $editorMode, $state): ?PageRenderContribution {
			if ($editorMode || !$site instanceof Site || null === $site->getId()) {
				return null;
			}
			if (null !== ($state['preview_context'] ?? null) || true === ($state['release_preview'] ?? false)) {
				return null;
			}

			$active = null !== $this->activationChecker ?
				$this->activationChecker->isActiveForSite(PopupsAndBannersBundle::PLUGIN_SLUG, $site) :
				in_array(PopupsAndBannersBundle::PLUGIN_SLUG, $site->getEnabledPlugins(), true);
			if (!$active) {
				return null;
			}

			$siteId = (int) $site->getId();
			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$campaigns = $this->repository->findActiveForSite($siteId, $now);
			if ([] === $campaigns) {
				return null;
			}

			$this->cacheTagCollector?->addListing($siteId, 'popup_campaign');

			$configs = [];
			foreach ($campaigns as $campaign) {
				$campaignId = (int) ($campaign->getId() ?? 0);
				$slug = $campaign->getSlug();
				if ('' === $slug) {
					continue;
				}

				if ($campaignId > 0) {
					$this->cacheTagCollector?->addObject($campaignId);
				}

				$endAt = $campaign->getEndAt();
				if (null !== $endAt) {
					$remaining = $endAt->getTimestamp() - $now->getTimestamp();
					if ($remaining > 0) {
						$this->cacheTagCollector?->capMaxAge($remaining);
					}
				}

				$targeting = $campaign->getTargetingRules();
				$requiresServerEval = $this->targetingEvaluator->requiresServerEvaluation($targeting) || null !== $campaign->getExperimentId();
				$canInline = PopupCampaign::TYPE_ANNOUNCEMENT_BAR === $campaign->getPopupType() && !$requiresServerEval;

				$item = [
					'id' => $campaignId,
					'slug' => $slug,
					'title' => $campaign->getTitle(),
					'type' => $campaign->getPopupType(),
					'placement' => $campaign->getPlacement(),
					'purpose' => $campaign->getPurpose(),
					'priority' => $campaign->getPriority(),
					'requireMarketingConsent' => $campaign->requiresMarketingConsent(),
					'trigger' => $campaign->getTriggerConfig(),
					'targeting' => $requiresServerEval ? [] : $targeting,
					'frequencyCap' => $campaign->getFrequencyCap(),
					'display' => $campaign->getDisplayOptions(),
					'requiresServerEval' => $requiresServerEval,
					'renderUrl' => sprintf('/_iikiti/popups/render/%s', rawurlencode($slug)),
				];

				if ($canInline) {
					$rendered = $this->contentRenderer->render($campaign, $site, $request);
					// Never inline embed-bearing markup into edge-cached pages; fetch via `private, no-store` render endpoint.
					if (!$this->contentRenderer->containsEmbed($rendered['html'])) {
						$item['inlineHtml'] = $rendered['html'];
						$item['inlineCss'] = $rendered['css'];
					}
				}

				$configs[] = $item;
			}

			if ([] === $configs) {
				return null;
			}

			return new PageRenderContribution(
				headHtml: [
					'<link rel="stylesheet" href="/plugin-assets/iikiti-popups-and-banners/dist/popups.css">',
					'<script type="module" src="/plugin-assets/iikiti-popups-and-banners/dist/popups-runtime.js"></script>',
				],
				jsonBlocks: [
					'iikiti-popups-config' => [
						'siteId' => $siteId,
						'endpoints' => [
							'evaluate' => '/_iikiti/popups/evaluate',
							'beacon' => '/_iikiti/popups/beacon',
						],
						'campaigns' => $configs,
					],
				],
			);
		};

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.popups.contribute', $work, 'popups') :
			$work();
	}
}
