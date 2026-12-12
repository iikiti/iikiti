<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Emits `<link rel="alternate" type="application/rss+xml">` and Atom discovery
 * tags in `<head>` when `iikiti-feeds` is active on a public (non-intranet) site.
 */
final readonly class FeedsPageRenderContributor implements PageRenderContributorInterface
{
	public const PLUGIN_SLUG = 'iikiti-feeds';

	public function __construct(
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
		if ($editorMode || !$site instanceof Site) {
			return null;
		}
		if (null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return null;
		}
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return null;
		}

		$scheme = $request->isSecure() ? 'https' : 'http';
		$domain = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
		$origin = is_string($domain) && '' !== trim($domain) && UriHelper::isValidHost(trim($domain))
			? $scheme.'://'.strtolower(trim($domain))
			: $request->getSchemeAndHttpHost();

		$rawName = $site->getProperties()->get('name')?->getValue();
		$rawTitle = $site->getProperties()->get('title')?->getValue();
		$siteTitle = is_string($rawName) && '' !== trim($rawName)
			? trim($rawName)
			: (is_string($rawTitle) && '' !== trim($rawTitle) ? trim($rawTitle) : 'Site');
		$escTitle = htmlspecialchars($siteTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$escOrigin = htmlspecialchars($origin, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		return new PageRenderContribution(
			headHtml: [
				sprintf('<link rel="alternate" type="application/rss+xml" title="%s RSS Feed" href="%s/feed.xml">', $escTitle, $escOrigin),
				sprintf('<link rel="alternate" type="application/atom+xml" title="%s Atom Feed" href="%s/atom.xml">', $escTitle, $escOrigin),
			],
		);
	}
}
