<?php

declare(strict_types=1);

namespace iikiti\Extension\Forma2026\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpFoundation\Request;

/**
 * Adds Forma-2026 theme body classes and fingerprinted static stylesheet link
 * when a page renders with the Forma theme active.
 */
final class Forma2026PageRenderContributor implements PageRenderContributorInterface
{
	public function __construct(
		private readonly ?PluginActivationChecker $activationChecker = null,
		private readonly ?Packages $assets = null,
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
		if (null !== $this->activationChecker && null !== $site && !$this->activationChecker->isActiveForSite('forma-2026', $site)) {
			return null;
		}

		if (!in_array($template->getLayout(), [Template::DEFAULT_LAYOUT, Template::LEGACY_DEFAULT_LAYOUT], true)) {
			return null;
		}

		$headHtml = [];
		if (null !== $this->assets) {
			try {
				$href = $this->assets->getUrl('build/forma-2026.css');
				if ('' !== $href) {
					$headHtml[] = sprintf('<link rel="stylesheet" href="%s">', htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
				}
			} catch (\Throwable) {
				// Asset manifest may not be built yet in isolated test environments.
			}
		}

		return new PageRenderContribution(headHtml: $headHtml, bodyClasses: ['forma-theme']);
	}
}
