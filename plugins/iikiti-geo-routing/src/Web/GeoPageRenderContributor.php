<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\GeoRouting\GeoRoutingBundle;
use iikiti\Extension\GeoRouting\Service\GeoSiteSettings;
use Symfony\Component\HttpFoundation\Request;

/**
 * Injects the visitor-agnostic client-side geo suggestion banner script when
 * enabled for the site. Never reads visitor geo during SSR, keeping HTML
 * responses 100% edge-cacheable.
 */
final readonly class GeoPageRenderContributor implements PageRenderContributorInterface
{
	public function __construct(
		private GeoSiteSettings $siteSettings,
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
			$this->activationChecker->isActiveForSite(GeoRoutingBundle::PLUGIN_SLUG, $site) :
			in_array(GeoRoutingBundle::PLUGIN_SLUG, $site->getEnabledPlugins(), true);
		if (!$active) {
			return null;
		}

		$settings = $this->siteSettings->forSite($site);
		if (!$settings['bannerEnabled']) {
			return null;
		}

		return new PageRenderContribution(
			headHtml: [
				'<link rel="stylesheet" href="/plugin-assets/iikiti-geo-routing/dist/geo-banner.css">',
				'<script type="module" src="/plugin-assets/iikiti-geo-routing/dist/geo-banner.js" data-geo-context-url="/_iikiti/geo/context"></script>',
			],
		);
	}
}
