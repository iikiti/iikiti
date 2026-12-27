<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\Directory\DirectoryBundle;
use Symfony\Component\HttpFoundation\Request;

/**
 * Enqueues static external `directory.css` and `directory.js` on pages when
 * `iikiti-directory` is active for the site (edge-cache-safe, never calls markUncacheable).
 */
final readonly class DirectoryPageRenderContributor implements PageRenderContributorInterface
{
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
		if ($editorMode || !$site instanceof Site || null === $site->getId()) {
			return null;
		}
		if (null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(DirectoryBundle::PLUGIN_SLUG, $site)) {
			return null;
		}

		return new PageRenderContribution(
			headHtml: [
				'<link rel="stylesheet" href="/plugin-assets/iikiti-directory/dist/directory.css">',
			],
			bodyAfter: [
				'<script type="module" src="/plugin-assets/iikiti-directory/dist/directory.js"></script>',
			],
		);
	}
}
