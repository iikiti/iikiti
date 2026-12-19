<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceCore\Event\OrderModifiedEvent;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;
use iikiti\Extension\EcommerceLicensing\Service\LicenseIssuanceService;
use iikiti\Extension\EcommerceLicensing\Service\LicenseLifecycleService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class LicenseOrderEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private LicenseIssuanceService $issuanceService,
		private LicenseLifecycleService $lifecycleService,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			OrderPlacedEvent::class => 'onOrderPlaced',
			PaymentStateChangedEvent::class => 'onPaymentStateChanged',
			OrderModifiedEvent::class => 'onOrderModified',
		];
	}

	public function onOrderPlaced(OrderPlacedEvent $event): void
	{
		if ('paid' !== $event->orderState || !$this->isActiveForSite($event->siteId)) {
			return;
		}

		$this->issuanceService->issueForOrder($event->siteId, $event->orderId, 'system');
	}

	public function onPaymentStateChanged(PaymentStateChangedEvent $event): void
	{
		if (null === $event->orderId || !$this->isActiveForSite($event->siteId)) {
			return;
		}

		if ('captured' === $event->toState) {
			$this->issuanceService->issueForOrder($event->siteId, $event->orderId, 'system');
		} elseif (in_array($event->toState, ['refunded', 'voided'], true)) {
			$this->lifecycleService->revokeAllForOrder($event->siteId, $event->orderId, 'order_refunded', 'system');
		}
	}

	public function onOrderModified(OrderModifiedEvent $event): void
	{
		if ('self_cancel' !== $event->modificationType || !$this->isActiveForSite($event->siteId)) {
			return;
		}

		$this->lifecycleService->revokeAllForOrder($event->siteId, $event->orderId, 'order_cancelled', 'system');
	}

	private function isActiveForSite(int $siteId): bool
	{
		if ($siteId <= 0) {
			return false;
		}
		$site = $this->entityManager->find(Site::class, $siteId);

		return $site instanceof Site && $this->activationChecker->isActiveForSite(EcommerceLicensingBundle::PLUGIN_SLUG, $site);
	}
}
