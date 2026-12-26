<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\EventSubscriber;

use iikiti\CMS\Cache\Edge\AnonymousLiveResponsePredicate;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Emits `X-Iikiti-Offline: allow` on anonymous, live-published responses when
 * PWA offline caching is enabled for the site. Runs cheap anonymity checks
 * first, rejects cookie-bearing requests, and strips any spoofed `allow` header
 * on ineligible responses.
 */
final readonly class PwaOfflineMarkerSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private AnonymousLiveResponsePredicate $predicate,
		private PluginActivationChecker $activationChecker,
		private SettingsManager $settingsManager,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::RESPONSE => ['onKernelResponse', -15],
		];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return;
		}

		$site = SiteRegistry::getCurrent();
		$siteId = $site->getId();
		$response = $event->getResponse();
		$existingMarker = $response->headers->get('X-Iikiti-Offline');

		if ('purge' === $existingMarker) {
			return;
		}

		// Cheap fail-closed predicate check before touching plugin/settings lookups.
		if (null === $siteId || !$this->predicate->isSatisfied($event->getRequest(), $response, $site, rejectAnyRequestCookie: true)) {
			if ('allow' === $existingMarker) {
				$response->headers->remove('X-Iikiti-Offline');
			}

			return;
		}

		if (!$this->activationChecker->isActiveForSite(PwaSettingsSchemaProvider::PLUGIN_SLUG, $site)) {
			if ('allow' === $existingMarker) {
				$response->headers->remove('X-Iikiti-Offline');
			}

			return;
		}

		$settings = $this->settingsManager->read(SettingsScope::Site, (int) $siteId, PwaSettingsSchemaProvider::NAMESPACE);
		$values = is_array($settings['values'] ?? null) ? $settings['values'] : [];
		if (false === ($values['enabled'] ?? false) || false === ($values['offlineEnabled'] ?? false)) {
			if ('allow' === $existingMarker) {
				$response->headers->remove('X-Iikiti-Offline');
			}

			return;
		}

		$response->headers->set('X-Iikiti-Offline', 'allow');
	}
}
