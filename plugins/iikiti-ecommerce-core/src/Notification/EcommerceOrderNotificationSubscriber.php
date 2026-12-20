<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Notification;

use iikiti\CMS\Notification\NotificationDispatcher;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Notification\NotificationSeverity;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Notifies store managers / admins when a new order is placed without touching
 * customer transactional confirmation emails.
 */
final readonly class EcommerceOrderNotificationSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private NotificationDispatcher $dispatcher,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			OrderPlacedEvent::class => 'onOrderPlaced',
		];
	}

	public function onOrderPlaced(OrderPlacedEvent $event): void
	{
		$formattedTotal = number_format($event->totalMinor / 100, 2);

		$this->dispatcher->dispatch(new NotificationMessage(
			category: 'ecommerce.order_placed',
			title: sprintf('New order #%s', $event->orderNumber),
			body: sprintf('Order #%s was placed for %s %s.', $event->orderNumber, $event->currencyCode, $formattedTotal),
			recipientRoleKeys: ['ROLE_SITE_MANAGER', 'ROLE_ADMIN'],
			siteId: $event->siteId,
			severity: NotificationSeverity::Success,
			actionUrl: '/admin/#/ecommerce/orders/'.$event->orderId,
			entityType: 'ecommerce_order',
			entityId: $event->orderId,
			payload: [
				'orderId' => $event->orderId,
				'orderNumber' => $event->orderNumber,
				'totalMinor' => $event->totalMinor,
				'currencyCode' => $event->currencyCode,
			],
			dedupeKey: 'order_placed_'.$event->orderId,
			allowSelf: true,
		));
	}
}
