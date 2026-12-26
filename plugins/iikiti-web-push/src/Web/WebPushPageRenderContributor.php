<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;
use iikiti\Extension\WebPush\Settings\WebPushSettingsSchemaProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * Emits a 100% deterministic, edge-cache-safe <script defer> loader tag for
 * Web Push when the plugin is active, enabled in site settings, and a VAPID key is configured.
 */
final readonly class WebPushPageRenderContributor implements PageRenderContributorInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private WebPushVapidKeyRepository $vapidKeyRepository,
		private SettingsManager $settingsManager,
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

		$siteId = (int) $site->getId();
		if (!$this->activationChecker->isActive(WebPushConsentDeclarationProvider::PLUGIN_SLUG, (string) $siteId)) {
			return null;
		}

		$settings = $this->settingsManager->read(SettingsScope::Site, $siteId, WebPushSettingsSchemaProvider::NAMESPACE);
		if (false === ($settings['values']['enabled'] ?? false)) {
			return null;
		}

		if (null === $this->vapidKeyRepository->findActiveForSite($siteId)) {
			return null;
		}

		return new PageRenderContribution(
			headHtml: [
				'<script type="module" src="/plugin-assets/iikiti-web-push/dist/push-client.js" data-config-url="/_push/config"></script>',
			],
		);
	}
}
