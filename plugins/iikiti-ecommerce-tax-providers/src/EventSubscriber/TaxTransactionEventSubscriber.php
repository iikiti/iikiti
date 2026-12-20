<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\EventSubscriber;

use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use iikiti\Extension\EcommerceTaxProviders\Message\CommitTaxTransactionMessage;
use iikiti\Extension\EcommerceTaxProviders\Message\VoidTaxTransactionMessage;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Dispatches async tax transaction commit/void/refund messages in response to
 * order placement, payment state changes, and order cancellation workflow transitions.
 */
final readonly class TaxTransactionEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private MessageBusInterface $messageBus,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			OrderPlacedEvent::class => 'onOrderPlaced',
			PaymentStateChangedEvent::class => 'onPaymentStateChanged',
			'workflow.ecommerce_order.completed.cancel' => 'onOrderCancelled',
		];
	}

	public function onOrderPlaced(OrderPlacedEvent $event): void
	{
		if ('paid' === $event->orderState) {
			$this->messageBus->dispatch(new CommitTaxTransactionMessage($event->siteId, $event->orderId));
		}
	}

	public function onPaymentStateChanged(PaymentStateChangedEvent $event): void
	{
		if (null === $event->orderId || $event->orderId <= 0) {
			return;
		}
		if (in_array($event->toState, ['captured', 'settled'], true)) {
			$this->messageBus->dispatch(new CommitTaxTransactionMessage($event->siteId, $event->orderId));
		} elseif ('partially_refunded' === $event->toState) {
			$this->messageBus->dispatch(new VoidTaxTransactionMessage($event->siteId, $event->orderId, $event->amountMinor, 'partial_refund'));
		} elseif (in_array($event->toState, ['refunded', 'voided'], true)) {
			$this->messageBus->dispatch(new VoidTaxTransactionMessage($event->siteId, $event->orderId, null, $event->toState));
		}
	}

	public function onOrderCancelled(CompletedEvent $event): void
	{
		$subject = $event->getSubject();
		if (!method_exists($subject, 'getSiteId') || !method_exists($subject, 'getId')) {
			return;
		}
		$siteId = (int) $subject->getSiteId();
		$orderId = (int) ($subject->getId() ?? 0);
		if ($siteId > 0 && $orderId > 0) {
			$this->messageBus->dispatch(new VoidTaxTransactionMessage($siteId, $orderId, null, 'order_cancelled'));
		}
	}
}
