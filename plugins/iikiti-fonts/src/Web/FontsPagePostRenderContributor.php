<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\BlockEditor\PagePostRenderContributorInterface;
use iikiti\Extension\Fonts\Controller\FontAssetController;
use iikiti\Extension\Fonts\Service\PageFontUsageAnalyzer;
use Symfony\Component\HttpFoundation\Request;

/**
 * Post-render contributor emitting dynamic `@font-face` stylesheet links and
 * `<link rel="preload">` hints only for fonts used on the rendered page.
 */
final readonly class FontsPagePostRenderContributor implements PagePostRenderContributorInterface
{
	public function __construct(
		private PageFontUsageAnalyzer $analyzer,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function contributeAfterRender(
		Request $request,
		?Site $site,
		?DbObject $object,
		Template $template,
		bool $editorMode,
		array $state,
		?\Closure $htmlProvider,
	): ?string {
		if (null !== $this->activationChecker) {
			$active = null !== $site ?
				$this->activationChecker->isActiveForSite(FontAssetController::PLUGIN_SLUG, $site) :
				$this->activationChecker->isActive(FontAssetController::PLUGIN_SLUG);
			if (!$active) {
				return null;
			}
		}

		return $this->analyzer->renderHeadHtml($request, $site, $editorMode, $state, $htmlProvider);
	}
}
