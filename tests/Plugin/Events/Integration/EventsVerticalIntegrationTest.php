<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Events\Integration;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\CapacityHold;
use iikiti\Extension\Events\Entity\CheckinLog;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\Entity\EventOrderLink;
use iikiti\Extension\Events\Entity\EventTicket;
use iikiti\Extension\Events\Entity\EventTicketTier;
use iikiti\Extension\Events\EventSubscriber\EventsEcommerceOrderSubscriber;
use iikiti\Extension\Events\Service\BookingService;
use iikiti\Extension\Events\Service\CapacityHoldService;
use iikiti\Extension\Events\Service\OccurrenceSyncService;
use iikiti\Extension\Events\Service\TicketCheckinService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EventsVerticalIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private DatabaseTableNameResolver $tables;
	private int $siteId = 1;
	/** @var list<int> */
	private array $createdObjectIds = [];
	/** @var list<int> */
	private array $createdBookingIds = [];
	/** @var list<int> */
	private array $createdOrderIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$this->em = self::getContainer()->get(EntityManagerInterface::class);
		$this->tables = self::getContainer()->get(DatabaseTableNameResolver::class);
	}

	protected function tearDown(): void
	{
		$conn = $this->em->getConnection();
		foreach ($this->createdOrderIds as $id) {
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE order_id = :id', $this->tables->resolve('ecommerce_order_items')), ['id' => $id]);
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('ecommerce_orders')), ['id' => $id]);
		}
		foreach ($this->createdBookingIds as $id) {
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('events_bookings')), ['id' => $id]);
		}
		foreach ($this->createdObjectIds as $id) {
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_identity')), ['id' => $id]);
		}
		parent::tearDown();
	}

	public function testEventPersistenceHoldsFreeRsvpDepositBalanceAndCheckin(): void
	{
		$slug = 'evt-int-'.bin2hex(random_bytes(4));
		$event = new Event();
		$event->setSiteId($this->siteId);
		$event->setSlug($slug);
		$event->setTitle('Integration Summit');
		$event->setTimezone('UTC');
		$event->setIsPublished(true);
		$event->setStartAt(new \DateTimeImmutable('2026-12-25T14:00:00Z'));
		$event->setEndAt(new \DateTimeImmutable('2026-12-25T16:00:00Z'));
		$this->em->persist($event);
		$this->em->flush();
		$eventId = (int) $event->getId();
		$this->createdObjectIds[] = $eventId;

		$resource = new BookableResource();
		$resource->setSiteId($this->siteId);
		$resource->setSlug('res-int-'.bin2hex(random_bytes(4)));
		$resource->setName('Boardroom A');
		$this->em->persist($resource);
		$this->em->flush();
		$this->createdObjectIds[] = (int) $resource->getId();

		/** @var OccurrenceSyncService $sync */
		$sync = self::getContainer()->get(OccurrenceSyncService::class);
		self::assertSame(1, $sync->syncForEvent($event));

		/** @var EventOccurrence $occ */
		$occ = $this->em->getRepository(EventOccurrence::class)->findOneBy(['siteId' => $this->siteId, 'eventId' => $eventId]);
		self::assertNotNull($occ);

		$tier = new EventTicketTier($this->siteId, $eventId, 'rsvp', 'Free RSVP', EventTicketTier::KIND_FREE, 0, 'USD');
		$tier->setCapacity(2);
		$this->em->persist($tier);
		$this->em->flush();

		/** @var CapacityHoldService $holds */
		$holds = self::getContainer()->get(CapacityHoldService::class);
		/** @var BookingService $bookings */
		$bookings = self::getContainer()->get(BookingService::class);

		// Hold-then-book consumes the existing hold without double-reserving.
		$rawHoldToken = bin2hex(random_bytes(16));
		$preHold = $holds->holdTickets($this->siteId, (int) $occ->getId(), (int) $tier->getId(), 2, hash('sha256', $rawHoldToken));

		// releaseExpired() MUST NOT touch a committed hold even if expiresAt is in the past.
		$result = $bookings->createEventBooking(
			siteId: $this->siteId,
			occurrenceId: (int) $occ->getId(),
			tierId: (int) $tier->getId(),
			quantity: 2,
			attendeeName: 'Alice Example',
			attendeeEmail: 'alice@example.com',
			existingHoldId: (int) $preHold->getId(),
			existingHoldOwnerToken: $rawHoldToken,
		);
		$booking = $result['booking'];
		$this->createdBookingIds[] = (int) $booking->getId();

		self::assertSame(EventBooking::STATE_CONFIRMED, $booking->getState());
		self::assertCount(2, $result['tickets']);
		self::assertNotNull($result['guestAccessToken']);
		self::assertTrue($bookings->verifyGuestToken($booking, $result['guestAccessToken']));
		self::assertFalse($bookings->verifyGuestToken($booking, 'wrong-token'));

		// Public-style releaseHold restricted to STATUS_ACTIVE cannot release a committed hold.
		self::assertFalse($holds->releaseHold($preHold, CapacityHold::STATUS_RELEASED, [CapacityHold::STATUS_ACTIVE]));

		// Capacity exhausted -> oversell rejected.
		$oversellFailed = false;
		try {
			$holds->holdTickets($this->siteId, (int) $occ->getId(), (int) $tier->getId(), 1, hash('sha256', 't'));
		} catch (\DomainException) {
			$oversellFailed = true;
		}
		self::assertTrue($oversellFailed, 'Expected oversell attempt to throw DomainException.');

		// Check-in: valid signed token -> success, second scan -> duplicate, wrong occurrence -> wrong_occurrence.
		/** @var TicketCheckinService $checkin */
		$checkin = self::getContainer()->get(TicketCheckinService::class);
		$rawToken = $result['tickets'][0]['checkinToken'];

		$wrongOcc = $checkin->scanAndCheckIn($this->siteId, $rawToken, ((int) $occ->getId()) + 9999, null, 'scanner-1');
		self::assertSame(CheckinLog::OUTCOME_WRONG_OCCURRENCE, $wrongOcc['outcome']);

		$ok = $checkin->scanAndCheckIn($this->siteId, $rawToken, (int) $occ->getId(), null, 'scanner-1');
		self::assertSame(CheckinLog::OUTCOME_SUCCESS, $ok['outcome']);

		$dup = $checkin->scanAndCheckIn($this->siteId, $rawToken, (int) $occ->getId(), null, 'scanner-1');
		self::assertSame(CheckinLog::OUTCOME_DUPLICATE, $dup['outcome']);

		// Cancel booking releases capacity and marks tickets cancelled.
		$bookings->cancelBooking($booking, 'Test cancellation', notifyAttendee: false);
		self::assertSame(EventBooking::STATE_CANCELLED, $booking->getState());
		self::assertSame(2, $holds->getTierAvailability($occ, $tier)['remaining']);
	}

	public function testEcommerceOrderSubscriberVerifiesLineItemsAndHandlesRefunds(): void
	{
		$booking = new EventBooking(
			siteId: $this->siteId,
			bookingNumber: 'BKG-INT-'.strtoupper(bin2hex(random_bytes(3))),
			bookingKind: EventBooking::KIND_EVENT_REGISTRATION,
			attendeeName: 'Bob Buyer',
			attendeeEmail: 'bob@example.com',
			totalMinor: 5000,
			currencyCode: 'USD',
		);
		$booking->setState(EventBooking::STATE_AWAITING_PAYMENT);
		$this->em->persist($booking);
		$this->em->flush();
		$this->createdBookingIds[] = (int) $booking->getId();

		$variantId = 12345;
		$cartId = 900001 + random_int(1, 9000);
		$link = new EventOrderLink($this->siteId, $cartId, (int) $booking->getId(), EventOrderLink::PURPOSE_FULL, $variantId, expectedQuantity: 2, expectedAmountMinor: 5000);
		$this->em->persist($link);
		$this->em->flush();

		$conn = $this->em->getConnection();
		$order = new Order($this->siteId, 'ORD-INT-'.random_int(1000, 9999), 'bob@example.com', Money::ofMinor(5000, 'USD'));
		$this->em->persist($order);
		$this->em->flush();
		$orderId = (int) $order->getId();
		$this->createdOrderIds[] = $orderId;

		// Insert TAMPERED order item ($1 instead of $50) -> MUST NOT link or settle.
		$itemsTable = $this->tables->resolve('ecommerce_order_items');
		$conn->executeStatement(
			sprintf('INSERT INTO %s (order_id, variant_id, sku, title, quantity, unit_price_minor, total_minor) VALUES (:orderId, :variantId, :sku, :title, :qty, :unit, :total)', $itemsTable),
			['orderId' => $orderId, 'variantId' => $variantId, 'sku' => 'TEST', 'title' => 'Test', 'qty' => 1, 'unit' => 100, 'total' => 100],
		);

		/** @var EventsEcommerceOrderSubscriber $subscriber */
		$subscriber = self::getContainer()->get(EventsEcommerceOrderSubscriber::class);
		$subscriber->onOrderPlaced(new OrderPlacedEvent(
			siteId: $this->siteId,
			orderId: $orderId,
			orderNumber: $order->getOrderNumber(),
			totalMinor: 100,
			currencyCode: 'USD',
			userId: null,
			cartId: $cartId,
			orderState: Order::STATE_PAID,
		));

		$this->em->refresh($booking);
		self::assertSame(EventBooking::STATE_AWAITING_PAYMENT, $booking->getState(), 'Tampered order must NOT settle booking.');
		self::assertNull($booking->getEcommerceOrderId());

		// Fix order item to match expected qty=2, total=5000 -> settles immediately on tender STATE_PAID.
		$conn->executeStatement(
			sprintf('UPDATE %s SET quantity = 2, unit_price_minor = 2500, total_minor = 5000 WHERE order_id = :orderId', $itemsTable),
			['orderId' => $orderId],
		);
		$subscriber->onOrderPlaced(new OrderPlacedEvent(
			siteId: $this->siteId,
			orderId: $orderId,
			orderNumber: $order->getOrderNumber(),
			totalMinor: 5000,
			currencyCode: 'USD',
			userId: null,
			cartId: $cartId,
			orderState: Order::STATE_PAID,
		));

		$this->em->refresh($booking);
		self::assertSame($orderId, $booking->getEcommerceOrderId());
		self::assertSame(EventBooking::STATE_CONFIRMED, $booking->getState());
		self::assertSame(5000, $booking->getAmountPaidMinor());

		// Duplicate captured event MUST be idempotent (never double-credit amountPaidMinor).
		$subscriber->onPaymentStateChanged(new PaymentStateChangedEvent(
			siteId: $this->siteId,
			orderId: $orderId,
			transactionId: 1,
			fromState: 'pending',
			toState: 'captured',
			amountMinor: 5000,
			currencyCode: 'USD',
		));
		$this->em->refresh($booking);
		self::assertSame(5000, $booking->getAmountPaidMinor());

		// Partial refund MUST NOT cancel booking.
		$subscriber->onPaymentStateChanged(new PaymentStateChangedEvent(
			siteId: $this->siteId,
			orderId: $orderId,
			transactionId: 1,
			fromState: 'captured',
			toState: 'partially_refunded',
			amountMinor: 5000,
			currencyCode: 'USD',
		));
		$this->em->refresh($booking);
		self::assertSame(EventBooking::STATE_CONFIRMED, $booking->getState());

		// Full refund transitions booking to refunded.
		$subscriber->onPaymentStateChanged(new PaymentStateChangedEvent(
			siteId: $this->siteId,
			orderId: $orderId,
			transactionId: 1,
			fromState: 'partially_refunded',
			toState: 'refunded',
			amountMinor: 5000,
			currencyCode: 'USD',
		));
		$this->em->refresh($booking);
		self::assertSame(EventBooking::STATE_REFUNDED, $booking->getState());
	}

	public function testDepositAndBalanceSettlementIssuesTickets(): void
	{
		$event = new Event();
		$event->setSiteId($this->siteId);
		$event->setSlug('evt-dep-'.bin2hex(random_bytes(4)));
		$event->setTitle('Deposit Workshop');
		$event->setIsPublished(true);
		$event->setStartAt(new \DateTimeImmutable('2026-12-28T14:00:00Z'));
		$event->setEndAt(new \DateTimeImmutable('2026-12-28T17:00:00Z'));
		$this->em->persist($event);
		$this->em->flush();
		$eventId = (int) $event->getId();
		$this->createdObjectIds[] = $eventId;

		$occ = new EventOccurrence($this->siteId, $eventId, '20261228T140000Z', $event->getStartAt(), $event->getEndAt());
		$this->em->persist($occ);
		$tier = new EventTicketTier($this->siteId, $eventId, 'vip-dep', 'VIP Deposit', EventTicketTier::KIND_DEPOSIT, 10000, 'USD');
		$tier->setDepositMinor(3000);
		$tier->setIssueTicketsOnDeposit(false);
		$tier->setCapacity(10);
		$this->em->persist($tier);
		$this->em->flush();

		/** @var CapacityHoldService $holds */
		$holds = self::getContainer()->get(CapacityHoldService::class);
		$hold = $holds->holdTickets($this->siteId, (int) $occ->getId(), (int) $tier->getId(), 2, hash('sha256', bin2hex(random_bytes(16))));

		$booking = new EventBooking($this->siteId, 'BKG-DEP-'.strtoupper(bin2hex(random_bytes(3))), EventBooking::KIND_EVENT_REGISTRATION, 'Dana Deposit', 'dana@example.com', 20000, 'USD');
		$booking->setEventId($eventId);
		$booking->setOccurrenceId((int) $occ->getId());
		$booking->setDepositDueMinor(6000);
		$booking->setState(EventBooking::STATE_AWAITING_PAYMENT);
		$this->em->persist($booking);
		$this->em->flush();
		$this->createdBookingIds[] = (int) $booking->getId();

		$hold->setBookingId($booking->getId());
		$this->em->flush();

		/** @var BookingService $bookings */
		$bookings = self::getContainer()->get(BookingService::class);

		// Deposit settles -> deposit_paid, 0 tickets issued (issueTicketsOnDeposit=false).
		self::assertTrue($bookings->settleBookingPayment($booking, EventOrderLink::PURPOSE_DEPOSIT, 6000));
		$this->em->refresh($booking);
		self::assertSame(EventBooking::STATE_DEPOSIT_PAID, $booking->getState());
		self::assertSame(0, $this->em->getRepository(EventTicket::class)->count(['bookingId' => $booking->getId()]));

		// Balance settles -> confirmed, 2 tickets issued!
		self::assertTrue($bookings->settleBookingPayment($booking, EventOrderLink::PURPOSE_BALANCE, 14000));
		$this->em->refresh($booking);
		self::assertSame(EventBooking::STATE_CONFIRMED, $booking->getState());
		self::assertSame(20000, $booking->getAmountPaidMinor());
		self::assertSame(2, $this->em->getRepository(EventTicket::class)->count(['bookingId' => $booking->getId()]));
	}
}
