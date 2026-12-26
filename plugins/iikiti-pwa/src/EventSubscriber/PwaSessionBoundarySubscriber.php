<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\EventSubscriber;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Emits `X-Iikiti-Offline: purge` on authenticated responses and logout
 * responses so the Service Worker deletes `iikiti-pwa-*-runtime` caches
 * (hygiene replacing Clear-Site-Data, which would break push subscriptions).
 */
final readonly class PwaSessionBoundarySubscriber implements EventSubscriberInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private ?Security $security = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::RESPONSE => ['onKernelResponse', -25],
			LogoutEvent::class => ['onLogout', -10],
		];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}
		if (null === $this->security?->getUser()) {
			return;
		}
		if (!$this->isActiveForCurrentSite()) {
			return;
		}

		$event->getResponse()->headers->set('X-Iikiti-Offline', 'purge');
	}

	public function onLogout(LogoutEvent $event): void
	{
		$response = $event->getResponse();
		if (null === $response || !$this->isActiveForCurrentSite()) {
			return;
		}

		$response->headers->set('X-Iikiti-Offline', 'purge');
	}

	private function isActiveForCurrentSite(): bool
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return false;
		}

		return $this->activationChecker->isActiveForSite(
			PwaSettingsSchemaProvider::PLUGIN_SLUG,
			SiteRegistry::getCurrent(),
		);
	}
}
