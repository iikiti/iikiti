<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\EventListener;

use iikiti\Extension\EcommerceCore\Event\StockAvailabilityChangedEvent;
use iikiti\Extension\EcommerceWishlists\Message\DispatchBackInStockAlertsMessage;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsEventListener(event: StockAvailabilityChangedEvent::class)]
final readonly class StockRestockedListener
{
	public function __construct(
		private MessageBusInterface $messageBus,
	) {
	}

	public function __invoke(StockAvailabilityChangedEvent $event): void
	{
		if (!$event->isRestocked()) {
			return;
		}

		$this->messageBus->dispatch(new DispatchBackInStockAlertsMessage(
			siteId: $event->siteId,
			variantId: $event->variantId,
			lastId: 0,
		));
	}
}
