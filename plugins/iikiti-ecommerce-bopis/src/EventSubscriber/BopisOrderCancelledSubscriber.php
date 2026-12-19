<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceBopis\Entity\PickupOrder;
use iikiti\Extension\EcommerceBopis\Service\PickupLifecycleService;
use iikiti\Extension\EcommerceCore\Event\OrderModifiedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Cancels linked PickupOrder and releases warehouse stock when a customer self-cancels a BOPIS order.
 */
final readonly class BopisOrderCancelledSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PickupLifecycleService $pickupLifecycleService,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			OrderModifiedEvent::class => 'onOrderModified',
		];
	}

	public function onOrderModified(OrderModifiedEvent $event): void
	{
		if ('self_cancel' !== $event->modificationType) {
			return;
		}

		$pickup = $this->entityManager->getRepository(PickupOrder::class)->findOneBy([
			'siteId' => $event->siteId,
			'orderId' => $event->orderId,
		]);
		if (!$pickup instanceof PickupOrder || null === $pickup->getId()) {
			return;
		}
		if (!in_array($pickup->getState(), [PickupOrder::STATE_PENDING, PickupOrder::STATE_PREPARING], true)) {
			return;
		}

		$this->pickupLifecycleService->cancel($event->siteId, $pickup->getId(), 'Customer self-cancelled order');
	}
}
