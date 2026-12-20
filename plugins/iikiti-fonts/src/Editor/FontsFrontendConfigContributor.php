<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Editor;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\BlockEditor\FrontendConfigContributorInterface;
use iikiti\CMS\Web\Font\SelfHostedFontCatalogInterface;
use iikiti\Extension\Fonts\Controller\FontAssetController;
use iikiti\Extension\Fonts\Service\PageFontUsageAnalyzer;

/**
 * Exposes resolved self-hosted font families and the editor preview stylesheet
 * URL to authorized Block Editor users via `window.iikiti.config.fonts`.
 */
final readonly class FontsFrontendConfigContributor implements FrontendConfigContributorInterface
{
	public function __construct(
		private SelfHostedFontCatalogInterface $catalog,
		private PageFontUsageAnalyzer $analyzer,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function contributeConfig(int $contextId, string $contextType, User $user, array $settingsContext): array
	{
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null !== $this->activationChecker) {
			$active = null !== $site ?
				$this->activationChecker->isActiveForSite(FontAssetController::PLUGIN_SLUG, $site) :
				$this->activationChecker->isActive(FontAssetController::PLUGIN_SLUG);
			if (!$active) {
				return [];
			}
		}

		$families = array_map(
			static fn ($summary): array => $summary->toArray(),
			$this->catalog->listFamiliesForSite($site),
		);

		return [
			'fonts' => [
				'families' => $families,
				'stylesheetHref' => $this->analyzer->compileEditorStylesheetHref($site),
			],
		];
	}
}
