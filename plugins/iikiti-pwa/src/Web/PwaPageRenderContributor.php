<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\Pwa\Manifest\WebManifestBuilder;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * Emits deterministic, edge-cache-safe PWA manifest, theme-color, apple-touch-icon,
 * stylesheet, and install/consent client loader tags when PWA is enabled on a public site.
 */
final readonly class PwaPageRenderContributor implements PageRenderContributorInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private SettingsManager $settingsManager,
		private WebManifestBuilder $manifestBuilder,
	) {
	}

	#[\Override]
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
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return null;
		}

		if (!$this->activationChecker->isActiveForSite(PwaSettingsSchemaProvider::PLUGIN_SLUG, $site)) {
			return null;
		}

		$siteId = (int) $site->getId();
		$settings = $this->settingsManager->read(SettingsScope::Site, $siteId, PwaSettingsSchemaProvider::NAMESPACE);
		$values = is_array($settings['values'] ?? null) ? $settings['values'] : [];
		if (false === ($values['enabled'] ?? false)) {
			return null;
		}

		$themeColor = WebManifestBuilder::normalizeHexColor((string) ($values['themeColor'] ?? ''), '#1e293b');

		$headHtml = [
			'<link rel="manifest" href="/manifest.webmanifest">',
			'<meta name="theme-color" content="'.$themeColor.'">',
			'<link rel="stylesheet" href="/plugin-assets/iikiti-pwa/dist/pwa-prompt.css">',
		];

		$appleIcon = $this->manifestBuilder->resolvePublicAssetUrl($site, $values, 'icon192AssetId');
		if (null !== $appleIcon) {
			$headHtml[] = '<link rel="apple-touch-icon" href="'.htmlspecialchars($appleIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">';
		}

		$headHtml[] = '<script type="module" src="/plugin-assets/iikiti-pwa/dist/pwa-client.js" data-config-url="/_pwa/config"></script>';

		return new PageRenderContribution(headHtml: $headHtml);
	}
}
