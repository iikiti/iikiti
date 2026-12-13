<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorQuickBooks\EventSubscriber;

use iikiti\CMS\Connectors\Message\DispatchConnectorOutboundMessage;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ConnectorQuickBooks\Connector\QuickBooksAccountingConnector;
use iikiti\Extension\ConnectorQuickBooks\ConnectorQuickBooksBundle;
use iikiti\Extension\EcommerceCore\Event\OrderModifiedEvent;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class QuickBooksOrderSyncSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private SiteRepository $sites,
		private ConnectorBindingRepository $bindings,
		private MessageBusInterface $messageBus,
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
		if (!$this->isSiteActive($event->siteId)) {
			return;
		}
		foreach ($this->bindings->findEnabledBySiteAndConnector($event->siteId, QuickBooksAccountingConnector::KEY) as $binding) {
			if (ConnectorBinding::DIRECTION_INBOUND === $binding->getDirection()) {
				continue;
			}
			$this->messageBus->dispatch(new DispatchConnectorOutboundMessage(
				bindingId: (int) $binding->getId(),
				siteId: $event->siteId,
				connectorKey: QuickBooksAccountingConnector::KEY,
				eventKey: 'ecommerce.order.placed',
				idempotencyKey: sprintf('qbo:%d:order:%d:placed', (int) $binding->getId(), $event->orderId),
				payload: [
					'orderId' => $event->orderId,
					'orderNumber' => $event->orderNumber,
					'totalMinor' => $event->totalMinor,
					'currencyCode' => $event->currencyCode,
					'userId' => $event->userId,
				],
			));
		}
	}

	public function onPaymentStateChanged(PaymentStateChangedEvent $event): void
	{
		if (!in_array($event->toState, ['captured', 'refunded', 'partially_refunded'], true)) {
			return;
		}
		if (!$this->isSiteActive($event->siteId)) {
			return;
		}
		foreach ($this->bindings->findEnabledBySiteAndConnector($event->siteId, QuickBooksAccountingConnector::KEY) as $binding) {
			if (ConnectorBinding::DIRECTION_INBOUND === $binding->getDirection()) {
				continue;
			}
			$this->messageBus->dispatch(new DispatchConnectorOutboundMessage(
				bindingId: (int) $binding->getId(),
				siteId: $event->siteId,
				connectorKey: QuickBooksAccountingConnector::KEY,
				eventKey: 'ecommerce.payment.'.$event->toState,
				idempotencyKey: sprintf('qbo:%d:tx:%d:%s', (int) $binding->getId(), $event->transactionId, $event->toState),
				payload: [
					'orderId' => $event->orderId,
					'totalMinor' => $event->amountMinor,
					'currencyCode' => $event->currencyCode,
				],
			));
		}
	}

	public function onOrderModified(OrderModifiedEvent $event): void
	{
		if ('cancelled' !== $event->modificationType || !$this->isSiteActive($event->siteId)) {
			return;
		}
		foreach ($this->bindings->findEnabledBySiteAndConnector($event->siteId, QuickBooksAccountingConnector::KEY) as $binding) {
			if (ConnectorBinding::DIRECTION_INBOUND === $binding->getDirection()) {
				continue;
			}
			$this->messageBus->dispatch(new DispatchConnectorOutboundMessage(
				bindingId: (int) $binding->getId(),
				siteId: $event->siteId,
				connectorKey: QuickBooksAccountingConnector::KEY,
				eventKey: 'ecommerce.order.cancelled',
				idempotencyKey: sprintf('qbo:%d:order:%d:cancelled', (int) $binding->getId(), $event->orderId),
				payload: ['orderId' => $event->orderId, 'orderNumber' => $event->orderNumber],
			));
		}
	}

	private function isSiteActive(int $siteId): bool
	{
		$site = $this->sites->find($siteId);

		return $site instanceof Site && $this->activationChecker->isActiveForSite(ConnectorQuickBooksBundle::PLUGIN_SLUG, $site);
	}
}
