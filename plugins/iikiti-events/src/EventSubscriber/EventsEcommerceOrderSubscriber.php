<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventOrderLink;
use iikiti\Extension\Events\Service\BookingService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class EventsEcommerceOrderSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private BookingService $bookingService,
		private AuditRecorder $auditRecorder,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			OrderPlacedEvent::class => 'onOrderPlaced',
			PaymentStateChangedEvent::class => 'onPaymentStateChanged',
		];
	}

	public function onOrderPlaced(OrderPlacedEvent $event): void
	{
		if (null === $event->cartId) {
			return;
		}

		// Filter by order_id IS NULL so a reused user Cart never re-links an already-settled booking.
		/** @var list<EventOrderLink> $links */
		$links = $this->entityManager->createQueryBuilder()->
			select('l')->
			from(EventOrderLink::class, 'l')->
			where('l.siteId = :siteId AND l.cartId = :cartId AND l.orderId IS NULL')->
			setParameter('siteId', $event->siteId)->
			setParameter('cartId', $event->cartId)->
			getQuery()->
			getResult();

		if ([] === $links) {
			return;
		}

		$itemsByVariant = $this->loadOrderItemsByVariant($event->orderId);

		foreach ($links as $link) {
			$matched = $itemsByVariant[$link->getExpectedVariantId()] ?? null;
			// Prevent payment bypass when a user removes or reduces the ticket variant in the cart.
			if (null === $matched || $matched['quantity'] < $link->getExpectedQuantity() || $matched['totalMinor'] < $link->getExpectedAmountMinor()) {
				$this->auditRecorder->record(
					action: 'events_booking_partial_refund',
					summary: sprintf('Order %d did not satisfy expected variant/qty/amount for booking #%d; link skipped.', $event->orderId, $link->getBookingId()),
					objectType: 'events_bookings',
					objectId: $link->getBookingId(),
					siteId: $event->siteId,
					actorType: 'system',
					details: [
						'orderId' => $event->orderId,
						'expectedVariantId' => $link->getExpectedVariantId(),
						'expectedQuantity' => $link->getExpectedQuantity(),
						'expectedAmountMinor' => $link->getExpectedAmountMinor(),
					],
				);
				continue;
			}

			$link->linkOrder($event->orderId);
			$booking = $this->entityManager->find(EventBooking::class, $link->getBookingId());
			if (null === $booking || $booking->getSiteId() !== $event->siteId) {
				continue;
			}
			if (EventOrderLink::PURPOSE_BALANCE === $link->getPaymentPurpose()) {
				$booking->setBalanceOrderId($event->orderId);
			} else {
				$booking->setEcommerceOrderId($event->orderId);
			}
			$this->entityManager->flush();

			// Tender-settled orders (e.g. gift card / store credit) reach STATE_PAID
			// straight inside placeOrder() without firing PaymentStateChangedEvent.
			if (Order::STATE_PAID === $event->orderState) {
				$this->bookingService->settleBookingPayment($booking, $link->getPaymentPurpose(), $link->getExpectedAmountMinor());
			}
		}
	}

	public function onPaymentStateChanged(PaymentStateChangedEvent $event): void
	{
		/** @var list<EventOrderLink> $links */
		$links = $this->entityManager->getRepository(EventOrderLink::class)->findBy([
			'siteId' => $event->siteId,
			'orderId' => $event->orderId,
		]);
		if ([] === $links) {
			return;
		}

		$itemsByVariant = $this->loadOrderItemsByVariant($event->orderId);

		foreach ($links as $link) {
			$booking = $this->entityManager->find(EventBooking::class, $link->getBookingId());
			if (null === $booking || $booking->getSiteId() !== $event->siteId) {
				continue;
			}

			$lineAmount = $itemsByVariant[$link->getExpectedVariantId()]['totalMinor'] ?? $link->getExpectedAmountMinor();

			match ($event->toState) {
				'captured' => $this->bookingService->settleBookingPayment($booking, $link->getPaymentPurpose(), min($lineAmount, $link->getExpectedAmountMinor() > 0 ? $link->getExpectedAmountMinor() : $lineAmount)),
				'partially_refunded' => $this->auditRecorder->record(
					action: 'events_booking_partial_refund',
					summary: sprintf('Partial refund recorded on order %d for booking %s (manual review required).', $event->orderId, $booking->getBookingNumber()),
					objectType: 'events_bookings',
					objectId: $booking->getId(),
					siteId: $event->siteId,
					actorType: 'system',
					details: ['orderId' => $event->orderId, 'transactionId' => $event->transactionId],
				),
				'refunded' => $this->safeCancel($booking, 'Order refunded', true),
				'voided' => $this->safeCancel($booking, 'Payment voided', false),
				default => null,
			};
		}
	}

	/**
	 * @return array<int, array{quantity: int, totalMinor: int}>
	 */
	private function loadOrderItemsByVariant(int $orderId): array
	{
		$table = $this->tableNames->resolve('ecommerce_order_items');
		$rows = $this->entityManager->getConnection()->fetchAllAssociative(
			sprintf('SELECT variant_id, SUM(quantity) AS qty, SUM(total_minor) AS total_minor FROM %s WHERE order_id = :orderId GROUP BY variant_id', $table),
			['orderId' => $orderId],
		);

		$map = [];
		foreach ($rows as $row) {
			$map[(int) $row['variant_id']] = [
				'quantity' => (int) $row['qty'],
				'totalMinor' => (int) $row['total_minor'],
			];
		}

		return $map;
	}

	private function safeCancel(EventBooking $booking, string $reason, bool $refunded): void
	{
		if (in_array($booking->getState(), [EventBooking::STATE_CANCELLED, EventBooking::STATE_REFUNDED, EventBooking::STATE_EXPIRED], true)) {
			return;
		}
		$this->bookingService->cancelBooking($booking, $reason, notifyAttendee: true, refunded: $refunded);
	}
}
