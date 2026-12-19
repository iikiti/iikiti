<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\EventSubscriber;

use iikiti\Extension\EcommerceBundles\Service\BundleInventoryService;
use iikiti\Extension\EcommerceCore\Event\OrderModifiedEvent;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class BundleOrderEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private BundleInventoryService $bundleInventoryService,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			PaymentStateChangedEvent::class => 'onPaymentStateChanged',
			OrderModifiedEvent::class => 'onOrderModified',
		];
	}

	public function onPaymentStateChanged(PaymentStateChangedEvent $event): void
	{
		if (null === $event->orderId || $event->orderId <= 0) {
			return;
		}

		if ('captured' === $event->toState) {
			$this->bundleInventoryService->commitOrderComponents($event->siteId, $event->orderId);
		} elseif (in_array($event->toState, ['refunded', 'voided'], true)) {
			$this->bundleInventoryService->restockOrderComponents(
				$event->siteId,
				$event->orderId,
				'payment_'.$event->toState,
			);
		}
	}

	public function onOrderModified(OrderModifiedEvent $event): void
	{
		if ('self_cancel' === $event->modificationType) {
			$this->bundleInventoryService->restockOrderComponents(
				$event->siteId,
				$event->orderId,
				'order_self_cancelled',
			);
		}
	}
}
