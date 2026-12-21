<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\EventSubscriber;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;
use iikiti\Extension\EcommerceB2b\Service\B2bInvoiceService;
use iikiti\Extension\EcommerceCore\Event\OrderModifiedEvent;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Automatically voids unpaid B2B invoices and releases reserved credit when
 * an order is cancelled (self_cancel, admin_cancel, or cancel) or payment is voided.
 */
final readonly class B2bOrderCancelledSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private B2bInvoiceService $invoiceService,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			OrderModifiedEvent::class => 'onOrderModified',
			PaymentStateChangedEvent::class => 'onPaymentStateChanged',
		];
	}

	public function onOrderModified(OrderModifiedEvent $event): void
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(EcommerceB2bBundle::PLUGIN_SLUG)) {
			return;
		}
		if (!in_array($event->modificationType, ['cancel', 'self_cancel', 'admin_cancel'], true)) {
			return;
		}
		$this->invoiceService->voidInvoiceForOrderIfPresent($event->siteId, $event->orderId, 'Order cancelled ('.$event->modificationType.')');
	}

	public function onPaymentStateChanged(PaymentStateChangedEvent $event): void
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(EcommerceB2bBundle::PLUGIN_SLUG)) {
			return;
		}
		if ('voided' === $event->toState && null !== $event->orderId) {
			$this->invoiceService->voidInvoiceForOrderIfPresent($event->siteId, $event->orderId, 'Payment voided');
		}
	}
}
