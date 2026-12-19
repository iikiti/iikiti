<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\CapacityHold;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\Entity\EventOrderLink;
use iikiti\Extension\Events\Entity\EventTicket;
use iikiti\Extension\Events\Entity\EventTicketTier;
use iikiti\Extension\Events\Mail\EventsEmailSenderProvider;
use iikiti\Extension\Events\Message\SendEventEmailMessage;
use iikiti\Extension\Events\Pipeline\EventsPipelineTriggerProvider;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;

final readonly class BookingService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private CapacityHoldService $holdService,
		private TicketCheckinService $checkinService,
		private EventsEcommerceBridge $ecommerceBridge,
		private AuditRecorder $auditRecorder,
		private MessageBusInterface $messageBus,
		private ?DatabaseTableNameResolver $tableNames = null,
		#[Target('events_booking')]
		private ?WorkflowInterface $bookingStateMachine = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * @param array<string, mixed>|null $customAnswers
	 *
	 * @return array{booking: EventBooking, guestAccessToken: string|null, tickets: list<array{ticketCode: string, checkinToken: string}>, cartId: int|null, checkoutUrl: string|null, guestCartToken: string|null}
	 */
	public function createEventBooking(
		int $siteId,
		int $occurrenceId,
		int $tierId,
		int $quantity,
		string $attendeeName,
		string $attendeeEmail,
		?string $attendeePhone = null,
		?int $userId = null,
		?string $guestCartToken = null,
		?array $customAnswers = null,
		?int $existingHoldId = null,
		?string $existingHoldOwnerToken = null,
		bool $requirePublished = true,
	): array {
		$occ = $this->entityManager->find(EventOccurrence::class, $occurrenceId);
		if (null === $occ || $occ->getSiteId() !== $siteId) {
			throw new \DomainException('Event occurrence not found.');
		}
		$tier = $this->entityManager->find(EventTicketTier::class, $tierId);
		if (null === $tier || $tier->getSiteId() !== $siteId || $tier->getEventId() !== $occ->getEventId()) {
			throw new \DomainException('Ticket tier not found.');
		}

		$isFree = EventTicketTier::KIND_FREE === $tier->getTierKind() || 0 === $tier->getPriceMinor();
		if (!$isFree && !$this->ecommerceBridge->isCheckoutActive($siteId)) {
			throw new \DomainException('Paid tickets require iikiti-ecommerce-checkout and iikiti-ecommerce-catalog to be active on this site.');
		}

		if (null !== $existingHoldId) {
			$hold = $this->holdService->validateActiveHoldForBooking(
				siteId: $siteId,
				holdId: $existingHoldId,
				rawOwnerToken: $existingHoldOwnerToken ?? '',
				expectedKind: CapacityHold::KIND_TICKET_TIER,
				occurrenceId: $occurrenceId,
				tierId: $tierId,
				quantity: $quantity,
			);
		} else {
			$hold = $this->holdService->holdTickets(
				siteId: $siteId,
				occurrenceId: $occurrenceId,
				tierId: $tierId,
				quantity: $quantity,
				ownerTokenHash: hash('sha256', bin2hex(random_bytes(16))),
				requirePublished: $requirePublished,
			);
		}

		$totalMinor = $tier->getPriceMinor() * $quantity;
		$isDeposit = EventTicketTier::KIND_DEPOSIT === $tier->getTierKind() && null !== $tier->getDepositMinor() && $tier->getDepositMinor() > 0;
		$depositDueMinor = $isDeposit ? ($tier->getDepositMinor() * $quantity) : 0;

		$booking = new EventBooking(
			siteId: $siteId,
			bookingNumber: $this->generateBookingNumber(),
			bookingKind: EventBooking::KIND_EVENT_REGISTRATION,
			attendeeName: $attendeeName,
			attendeeEmail: $attendeeEmail,
			totalMinor: $totalMinor,
			currencyCode: $tier->getCurrencyCode(),
			userId: $userId,
		);
		$booking->setEventId($occ->getEventId());
		$booking->setOccurrenceId($occurrenceId);
		$booking->setSlotStartAt($occ->getStartAt());
		$booking->setSlotEndAt($occ->getEndAt());
		$booking->setAttendeePhone($attendeePhone);
		$booking->setDepositDueMinor($depositDueMinor);
		$booking->setCustomAnswersJson($customAnswers);

		$rawGuestToken = null;
		if (null === $userId) {
			$rawGuestToken = bin2hex(random_bytes(32));
			$booking->setGuestAccessTokenHash(
				hash('sha256', $rawGuestToken),
				new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify('+90 days'),
			);
		}

		$this->entityManager->persist($booking);
		$this->entityManager->flush();

		$hold->setBookingId($booking->getId());
		$this->applyTransition($booking, 'hold');
		$this->entityManager->flush();

		$this->auditRecorder->record(
			action: 'events_booking_created',
			summary: sprintf('Created event booking %s', $booking->getBookingNumber()),
			objectType: 'events_bookings',
			objectId: $booking->getId(),
			siteId: $siteId,
		);
		$this->dispatchBookingTrigger(EventsPipelineTriggerProvider::TRIGGER_BOOKING_CREATED, $booking);

		$issuedTickets = [];
		$cartId = null;
		$checkoutUrl = null;
		$mintedGuestCartToken = null;

		if ($isFree) {
			$this->applyTransition($booking, 'confirm_free');
			$issuedTickets = $this->issueTicketsForBooking($booking, $tier, $quantity);
			$this->entityManager->flush();
			$this->holdService->commitHold($hold, $booking);

			$this->auditRecorder->record(
				action: 'events_booking_confirmed',
				summary: sprintf('Confirmed free RSVP booking %s', $booking->getBookingNumber()),
				objectType: 'events_bookings',
				objectId: $booking->getId(),
				siteId: $siteId,
			);
			$this->dispatchBookingConfirmed($booking, count($issuedTickets));
			$this->checkAndDispatchLowCapacity($occ, $tier);

			$this->messageBus->dispatch(new SendEventEmailMessage(
				siteId: $siteId,
				bookingId: (int) $booking->getId(),
				senderKey: EventsEmailSenderProvider::BOOKING_CONFIRMATION,
			));
		} else {
			$variantId = $isDeposit ? $tier->getEcommerceDepositVariantId() : $tier->getEcommerceVariantId();
			if (null === $variantId) {
				$this->failPendingBooking($booking, $hold);
				throw new \DomainException('Ticket tier is not yet synced with an e-commerce product variant.');
			}

			$purpose = $isDeposit ? EventOrderLink::PURPOSE_DEPOSIT : EventOrderLink::PURPOSE_FULL;
			try {
				$cartInfo = $this->ecommerceBridge->attachBookingToCart($booking, $variantId, $quantity, $purpose, $userId, $guestCartToken);
			} catch (\Throwable $e) {
				$this->failPendingBooking($booking, $hold);
				throw $e;
			}

			$this->applyTransition($booking, 'submit_payment');
			$this->entityManager->flush();

			$cartId = $cartInfo['cartId'];
			$checkoutUrl = $cartInfo['checkoutUrl'];
			$mintedGuestCartToken = $cartInfo['guestCartToken'];
		}

		return [
			'booking' => $booking,
			'guestAccessToken' => $rawGuestToken,
			'tickets' => $issuedTickets,
			'cartId' => $cartId,
			'checkoutUrl' => $checkoutUrl,
			'guestCartToken' => $mintedGuestCartToken,
		];
	}

	/**
	 * @return array{booking: EventBooking, guestAccessToken: string|null, cartId: int|null, checkoutUrl: string|null, guestCartToken: string|null}
	 */
	public function createResourceBooking(
		int $siteId,
		int $resourceId,
		\DateTimeImmutable $slotStartUtc,
		\DateTimeImmutable $slotEndUtc,
		int $quantity,
		string $attendeeName,
		string $attendeeEmail,
		?string $attendeePhone = null,
		?int $userId = null,
		?string $guestCartToken = null,
		?string $notes = null,
		?int $existingHoldId = null,
		?string $existingHoldOwnerToken = null,
	): array {
		$resource = $this->entityManager->find(BookableResource::class, $resourceId);
		if (null === $resource || (int) $resource->getSiteId() !== $siteId || !$resource->isEnabled()) {
			throw new \DomainException('Bookable resource not found or disabled.');
		}

		$isFree = 0 === $resource->getPriceMinor();
		if (!$isFree && !$this->ecommerceBridge->isCheckoutActive($siteId)) {
			throw new \DomainException('Paid resource bookings require iikiti-ecommerce-checkout and iikiti-ecommerce-catalog to be active.');
		}

		if (null !== $existingHoldId) {
			$hold = $this->holdService->validateActiveHoldForBooking(
				siteId: $siteId,
				holdId: $existingHoldId,
				rawOwnerToken: $existingHoldOwnerToken ?? '',
				expectedKind: CapacityHold::KIND_RESOURCE_SLOT,
				resourceId: $resourceId,
				quantity: $quantity,
			);
		} else {
			$hold = $this->holdService->holdResourceSlot(
				siteId: $siteId,
				resourceId: $resourceId,
				slotStartUtc: $slotStartUtc,
				slotEndUtc: $slotEndUtc,
				quantity: $quantity,
				ownerTokenHash: hash('sha256', bin2hex(random_bytes(16))),
			);
		}

		$booking = new EventBooking(
			siteId: $siteId,
			bookingNumber: $this->generateBookingNumber(),
			bookingKind: EventBooking::KIND_RESOURCE_BOOKING,
			attendeeName: $attendeeName,
			attendeeEmail: $attendeeEmail,
			totalMinor: $resource->getPriceMinor() * $quantity,
			currencyCode: $resource->getCurrencyCode(),
			userId: $userId,
		);
		$booking->setResourceId($resourceId);
		$booking->setSlotStartAt($slotStartUtc);
		$booking->setSlotEndAt($slotEndUtc);
		$booking->setAttendeePhone($attendeePhone);
		$booking->setNotes($notes);

		$rawGuestToken = null;
		if (null === $userId) {
			$rawGuestToken = bin2hex(random_bytes(32));
			$booking->setGuestAccessTokenHash(
				hash('sha256', $rawGuestToken),
				new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify('+90 days'),
			);
		}

		$this->entityManager->persist($booking);
		$this->entityManager->flush();

		$hold->setBookingId($booking->getId());
		$this->applyTransition($booking, 'hold');
		$this->entityManager->flush();

		$this->dispatchBookingTrigger(EventsPipelineTriggerProvider::TRIGGER_BOOKING_CREATED, $booking);

		$cartId = null;
		$checkoutUrl = null;
		$mintedGuestCartToken = null;
		if ($isFree) {
			$this->applyTransition($booking, 'confirm_free');
			$this->holdService->commitHold($hold, $booking);
			$this->entityManager->flush();

			$this->dispatchBookingConfirmed($booking, 0);
			$this->messageBus->dispatch(new SendEventEmailMessage(
				siteId: $siteId,
				bookingId: (int) $booking->getId(),
				senderKey: EventsEmailSenderProvider::BOOKING_CONFIRMATION,
			));
		} else {
			$variantId = $resource->getEcommerceVariantId();
			if (null === $variantId) {
				$this->failPendingBooking($booking, $hold);
				throw new \DomainException('Resource is not yet synced with an e-commerce product variant.');
			}
			try {
				$cartInfo = $this->ecommerceBridge->attachBookingToCart($booking, $variantId, $quantity, EventOrderLink::PURPOSE_FULL, $userId, $guestCartToken);
			} catch (\Throwable $e) {
				$this->failPendingBooking($booking, $hold);
				throw $e;
			}
			$this->applyTransition($booking, 'submit_payment');
			$this->entityManager->flush();

			$cartId = $cartInfo['cartId'];
			$checkoutUrl = $cartInfo['checkoutUrl'];
			$mintedGuestCartToken = $cartInfo['guestCartToken'];
		}

		return [
			'booking' => $booking,
			'guestAccessToken' => $rawGuestToken,
			'cartId' => $cartId,
			'checkoutUrl' => $checkoutUrl,
			'guestCartToken' => $mintedGuestCartToken,
		];
	}

	/**
	 * Attaches the balance variant of a deposit_paid booking to a cart for checkout.
	 *
	 * @return array{cartId: int, checkoutUrl: string, guestCartToken: string|null}
	 */
	public function initiateBalancePayment(EventBooking $booking, ?int $userId, ?string $guestCartToken): array
	{
		if (EventBooking::STATE_DEPOSIT_PAID !== $booking->getState() || $booking->getBalanceDueMinor() <= 0) {
			throw new \DomainException('Booking does not have a pending balance due.');
		}

		$siteId = $booking->getSiteId();
		/** @var list<CapacityHold> $holds */
		$holds = $this->entityManager->getRepository(CapacityHold::class)->findBy([
			'siteId' => $siteId,
			'bookingId' => $booking->getId(),
		]);
		$tierHold = $holds[0] ?? null;
		if (null === $tierHold || null === $tierHold->getTierId()) {
			throw new \DomainException('Unable to locate ticket tier for balance payment.');
		}

		$tier = $this->entityManager->find(EventTicketTier::class, $tierHold->getTierId());
		if (null === $tier || $tier->getSiteId() !== $siteId || null === $tier->getEcommerceBalanceVariantId()) {
			throw new \DomainException('Balance product variant is not configured for this ticket tier.');
		}

		return $this->ecommerceBridge->attachBookingToCart(
			booking: $booking,
			variantId: $tier->getEcommerceBalanceVariantId(),
			quantity: $tierHold->getQuantity(),
			paymentPurpose: EventOrderLink::PURPOSE_BALANCE,
			userId: $userId,
			guestCartToken: $guestCartToken,
		);
	}

	public function settleBookingPayment(EventBooking $booking, string $paymentPurpose, int $amountMinor): bool
	{
		$bookingId = $booking->getId();
		$siteId = $booking->getSiteId();
		if (null === $bookingId) {
			return false;
		}

		/** @var array{settled: bool, booking: EventBooking|null, ticketCount: int, occ: EventOccurrence|null, tier: EventTicketTier|null} $outcome */
		$outcome = $this->entityManager->wrapInTransaction(function () use ($bookingId, $siteId, $paymentPurpose, $amountMinor): array {
			/** @var EventBooking|null $locked */
			$locked = $this->entityManager->find(EventBooking::class, $bookingId, LockMode::PESSIMISTIC_WRITE);
			if (null === $locked || $locked->getSiteId() !== $siteId) {
				return ['settled' => false, 'booking' => null, 'ticketCount' => 0, 'occ' => null, 'tier' => null];
			}

			$transition = match ($paymentPurpose) {
				EventOrderLink::PURPOSE_DEPOSIT => 'confirm_deposit',
				EventOrderLink::PURPOSE_BALANCE => 'complete_balance',
				default => 'confirm_paid',
			};

			// Idempotency / terminal-state guard: never double-credit or resurrect cancelled/expired bookings.
			if (null !== $this->bookingStateMachine && !$this->bookingStateMachine->can($locked, $transition)) {
				return ['settled' => false, 'booking' => $locked, 'ticketCount' => 0, 'occ' => null, 'tier' => null];
			}
			if (null === $this->bookingStateMachine) {
				$allowed = match ($transition) {
					'confirm_deposit', 'confirm_paid' => [EventBooking::STATE_HELD, EventBooking::STATE_AWAITING_PAYMENT],
					'complete_balance' => [EventBooking::STATE_DEPOSIT_PAID],
				};
				if (!in_array($locked->getState(), $allowed, true)) {
					return ['settled' => false, 'booking' => $locked, 'ticketCount' => 0, 'occ' => null, 'tier' => null];
				}
			}

			$locked->setAmountPaidMinor($locked->getAmountPaidMinor() + max(0, $amountMinor));
			$this->applyTransition($locked, $transition);

			/** @var list<CapacityHold> $holds */
			$holds = $this->entityManager->createQueryBuilder()->
				select('h')->
				from(CapacityHold::class, 'h')->
				where('h.siteId = :siteId AND h.bookingId = :bookingId AND h.status IN (:statuses)')->
				setParameter('siteId', $siteId)->
				setParameter('bookingId', $bookingId)->
				setParameter('statuses', [CapacityHold::STATUS_ACTIVE, CapacityHold::STATUS_COMMITTED])->
				getQuery()->
				getResult();

			foreach ($holds as $hold) {
				if (CapacityHold::STATUS_ACTIVE === $hold->getStatus()) {
					$this->holdService->commitHold($hold, $locked);
				}
			}

			$ticketCount = 0;
			$occ = null;
			$tier = null;
			if (null !== $locked->getOccurrenceId() && null !== $locked->getEventId()) {
				$ticketsTable = $this->resolveTable('events_tickets');
				$existingCount = (int) $this->entityManager->getConnection()->fetchOne(
					sprintf('SELECT COUNT(*) FROM %s WHERE site_id = :siteId AND booking_id = :bookingId', $ticketsTable),
					['siteId' => $siteId, 'bookingId' => $bookingId],
				);

				$firstHold = $holds[0] ?? null;
				if (null !== $firstHold && null !== $firstHold->getTierId()) {
					$candidateTier = $this->entityManager->find(EventTicketTier::class, $firstHold->getTierId());
					if (null !== $candidateTier && $candidateTier->getSiteId() === $siteId) {
						$tier = $candidateTier;
					}
				}
				$candidateOcc = $this->entityManager->find(EventOccurrence::class, $locked->getOccurrenceId());
				if (null !== $candidateOcc && $candidateOcc->getSiteId() === $siteId) {
					$occ = $candidateOcc;
				}

				$shouldIssue = 0 === $existingCount && null !== $tier && (
					EventOrderLink::PURPOSE_DEPOSIT !== $paymentPurpose || $tier->isIssueTicketsOnDeposit()
				);
				if ($shouldIssue) {
					$issued = $this->issueTicketsForBooking($locked, $tier, $firstHold->getQuantity());
					$ticketCount = count($issued);
				} else {
					$ticketCount = $existingCount;
				}
			}

			$this->entityManager->flush();

			return ['settled' => true, 'booking' => $locked, 'ticketCount' => $ticketCount, 'occ' => $occ, 'tier' => $tier];
		});

		if (!$outcome['settled'] || null === $outcome['booking']) {
			return false;
		}

		$settledBooking = $outcome['booking'];
		if (EventOrderLink::PURPOSE_DEPOSIT === $paymentPurpose) {
			$this->auditRecorder->record(
				action: 'events_booking_deposit_paid',
				summary: sprintf('Deposit paid for booking %s', $settledBooking->getBookingNumber()),
				objectType: 'events_bookings',
				objectId: $settledBooking->getId(),
				siteId: $siteId,
			);
			$this->pipelineDispatcher?->dispatch(
				siteId: $siteId,
				triggerKey: EventsPipelineTriggerProvider::TRIGGER_BOOKING_DEPOSIT_PAID,
				triggerPayload: [
					'site_id' => $siteId,
					'booking_id' => $settledBooking->getId(),
					'booking_number' => $settledBooking->getBookingNumber(),
					'event_id' => $settledBooking->getEventId(),
					'occurrence_id' => $settledBooking->getOccurrenceId(),
					'user_id' => $settledBooking->getUserId(),
					'attendee_email' => $settledBooking->getAttendeeEmail(),
					'amount_paid_minor' => $settledBooking->getAmountPaidMinor(),
					'balance_due_minor' => $settledBooking->getBalanceDueMinor(),
					'currency_code' => $settledBooking->getCurrencyCode(),
				],
				idempotencyKey: sprintf('evt_deposit:%d:%d', $siteId, $settledBooking->getId() ?? 0),
			);
			$this->messageBus->dispatch(new SendEventEmailMessage(
				siteId: $siteId,
				bookingId: (int) $settledBooking->getId(),
				senderKey: EventsEmailSenderProvider::DEPOSIT_RECEIPT,
				includeIcs: false,
			));
		} else {
			$this->auditRecorder->record(
				action: 'events_booking_confirmed',
				summary: sprintf('Confirmed paid booking %s', $settledBooking->getBookingNumber()),
				objectType: 'events_bookings',
				objectId: $settledBooking->getId(),
				siteId: $siteId,
			);
			$this->dispatchBookingConfirmed($settledBooking, $outcome['ticketCount']);
			$this->messageBus->dispatch(new SendEventEmailMessage(
				siteId: $siteId,
				bookingId: (int) $settledBooking->getId(),
				senderKey: EventsEmailSenderProvider::BOOKING_CONFIRMATION,
			));
		}

		if (null !== $outcome['occ'] && null !== $outcome['tier']) {
			$this->checkAndDispatchLowCapacity($outcome['occ'], $outcome['tier']);
		}

		return true;
	}

	public function cancelBooking(EventBooking $booking, string $reason = '', bool $notifyAttendee = true, bool $refunded = false): void
	{
		$siteId = $booking->getSiteId();
		$targetTransition = $refunded ? 'refund' : 'cancel';
		$this->applyTransition($booking, $targetTransition);
		$this->entityManager->flush();

		/** @var list<CapacityHold> $holds */
		$holds = $this->entityManager->getRepository(CapacityHold::class)->findBy([
			'siteId' => $siteId,
			'bookingId' => $booking->getId(),
		]);
		foreach ($holds as $hold) {
			if (in_array($hold->getStatus(), [CapacityHold::STATUS_ACTIVE, CapacityHold::STATUS_COMMITTED], true)) {
				$this->holdService->releaseHold($hold, CapacityHold::STATUS_RELEASED);
			}
		}

		/** @var list<EventTicket> $tickets */
		$tickets = $this->entityManager->getRepository(EventTicket::class)->findBy([
			'siteId' => $siteId,
			'bookingId' => $booking->getId(),
		]);
		foreach ($tickets as $ticket) {
			if (in_array($ticket->getStatus(), [EventTicket::STATUS_ISSUED, EventTicket::STATUS_CHECKED_IN], true)) {
				$ticket->setStatus($refunded ? EventTicket::STATUS_REFUNDED : EventTicket::STATUS_CANCELLED);
			}
		}
		$this->entityManager->flush();

		$this->auditRecorder->record(
			action: $refunded ? 'events_booking_refunded' : 'events_booking_cancelled',
			summary: sprintf('%s booking %s', $refunded ? 'Refunded' : 'Cancelled', $booking->getBookingNumber()),
			objectType: 'events_bookings',
			objectId: $booking->getId(),
			siteId: $siteId,
			details: ['reason' => $reason],
		);

		$this->pipelineDispatcher?->dispatch(
			siteId: $siteId,
			triggerKey: EventsPipelineTriggerProvider::TRIGGER_BOOKING_CANCELLED,
			triggerPayload: [
				'site_id' => $siteId,
				'booking_id' => $booking->getId(),
				'booking_number' => $booking->getBookingNumber(),
				'booking_kind' => $booking->getBookingKind(),
				'event_id' => $booking->getEventId(),
				'occurrence_id' => $booking->getOccurrenceId(),
				'resource_id' => $booking->getResourceId(),
				'state' => $booking->getState(),
				'reason' => $reason,
			],
			idempotencyKey: sprintf('evt_cancel:%d:%d:%s', $siteId, $booking->getId() ?? 0, $booking->getState()),
		);

		if ($notifyAttendee) {
			$this->messageBus->dispatch(new SendEventEmailMessage(
				siteId: $siteId,
				bookingId: (int) $booking->getId(),
				senderKey: EventsEmailSenderProvider::BOOKING_CANCELLED,
				reason: $reason,
				includeIcs: true,
				cancelIcs: true,
			));
		}
	}

	public function markNoShow(EventBooking $booking): void
	{
		$this->applyTransition($booking, 'mark_no_show');
		$this->entityManager->flush();
	}

	public function verifyGuestToken(EventBooking $booking, ?string $rawToken): bool
	{
		if (null === $rawToken || '' === trim($rawToken)) {
			return false;
		}
		$storedHash = $booking->getGuestAccessTokenHash();
		$expiresAt = $booking->getGuestAccessTokenExpiresAt();
		if (null === $storedHash || '' === $storedHash) {
			return false;
		}
		if (null !== $expiresAt && $expiresAt < new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
			return false;
		}

		return hash_equals($storedHash, hash('sha256', trim($rawToken)));
	}

	private function failPendingBooking(EventBooking $booking, CapacityHold $hold): void
	{
		$this->holdService->releaseHold($hold, CapacityHold::STATUS_RELEASED, [CapacityHold::STATUS_ACTIVE]);
		if (EventBooking::STATE_CANCELLED !== $booking->getState()) {
			$this->applyTransition($booking, 'cancel');
			$this->entityManager->flush();
		}
	}

	/**
	 * @return list<array{ticketCode: string, checkinToken: string}>
	 */
	private function issueTicketsForBooking(EventBooking $booking, EventTicketTier $tier, int $quantity): array
	{
		$siteId = $booking->getSiteId();
		$bookingId = (int) $booking->getId();
		$eventId = (int) $booking->getEventId();
		$occurrenceId = (int) $booking->getOccurrenceId();
		$tierId = (int) $tier->getId();

		$issued = [];
		for ($i = 0; $i < $quantity; ++$i) {
			$code = $this->checkinService->generateTicketCode();
			$minted = $this->checkinService->mintCheckinToken($siteId, $occurrenceId);
			$ticket = new EventTicket(
				siteId: $siteId,
				bookingId: $bookingId,
				eventId: $eventId,
				occurrenceId: $occurrenceId,
				tierId: $tierId,
				ticketCode: $code,
				holderName: $booking->getAttendeeName(),
				holderEmail: $booking->getAttendeeEmail(),
				checkinTokenHash: $minted['tokenHash'],
			);
			$this->entityManager->persist($ticket);
			$issued[] = [
				'ticketCode' => $code,
				'checkinToken' => $minted['rawToken'],
			];
		}

		return $issued;
	}

	private function applyTransition(EventBooking $booking, string $transition): void
	{
		if (null !== $this->bookingStateMachine) {
			if (!$this->bookingStateMachine->can($booking, $transition)) {
				throw new \DomainException(sprintf('Transition "%s" is not allowed from booking state "%s".', $transition, $booking->getState()));
			}
			$this->bookingStateMachine->apply($booking, $transition);

			return;
		}

		$rules = [
			'hold' => [[EventBooking::STATE_DRAFT], EventBooking::STATE_HELD],
			'submit_payment' => [[EventBooking::STATE_DRAFT, EventBooking::STATE_HELD], EventBooking::STATE_AWAITING_PAYMENT],
			'confirm_free' => [[EventBooking::STATE_DRAFT, EventBooking::STATE_HELD], EventBooking::STATE_CONFIRMED],
			'confirm_deposit' => [[EventBooking::STATE_HELD, EventBooking::STATE_AWAITING_PAYMENT], EventBooking::STATE_DEPOSIT_PAID],
			'confirm_paid' => [[EventBooking::STATE_HELD, EventBooking::STATE_AWAITING_PAYMENT], EventBooking::STATE_CONFIRMED],
			'complete_balance' => [[EventBooking::STATE_DEPOSIT_PAID], EventBooking::STATE_CONFIRMED],
			'cancel' => [[EventBooking::STATE_DRAFT, EventBooking::STATE_HELD, EventBooking::STATE_AWAITING_PAYMENT, EventBooking::STATE_DEPOSIT_PAID, EventBooking::STATE_CONFIRMED], EventBooking::STATE_CANCELLED],
			'refund' => [[EventBooking::STATE_DEPOSIT_PAID, EventBooking::STATE_CONFIRMED, EventBooking::STATE_CANCELLED], EventBooking::STATE_REFUNDED],
			'expire' => [[EventBooking::STATE_DRAFT, EventBooking::STATE_HELD, EventBooking::STATE_AWAITING_PAYMENT], EventBooking::STATE_EXPIRED],
			'mark_no_show' => [[EventBooking::STATE_CONFIRMED], EventBooking::STATE_NO_SHOW],
		];
		if (!isset($rules[$transition]) || !in_array($booking->getState(), $rules[$transition][0], true)) {
			throw new \DomainException(sprintf('Transition "%s" is not allowed from booking state "%s".', $transition, $booking->getState()));
		}
		$booking->setState($rules[$transition][1]);
	}

	private function dispatchBookingTrigger(string $triggerKey, EventBooking $booking): void
	{
		$this->pipelineDispatcher?->dispatch(
			siteId: $booking->getSiteId(),
			triggerKey: $triggerKey,
			triggerPayload: [
				'site_id' => $booking->getSiteId(),
				'booking_id' => $booking->getId(),
				'booking_number' => $booking->getBookingNumber(),
				'booking_kind' => $booking->getBookingKind(),
				'event_id' => $booking->getEventId(),
				'occurrence_id' => $booking->getOccurrenceId(),
				'resource_id' => $booking->getResourceId(),
				'user_id' => $booking->getUserId(),
				'attendee_name' => $booking->getAttendeeName(),
				'attendee_email' => $booking->getAttendeeEmail(),
				'state' => $booking->getState(),
				'total_minor' => $booking->getTotalMinor(),
				'deposit_due_minor' => $booking->getDepositDueMinor(),
				'currency_code' => $booking->getCurrencyCode(),
			],
			idempotencyKey: sprintf('%s:%d:%d', $triggerKey, $booking->getSiteId(), $booking->getId() ?? 0),
		);
	}

	private function dispatchBookingConfirmed(EventBooking $booking, int $ticketCount): void
	{
		$this->pipelineDispatcher?->dispatch(
			siteId: $booking->getSiteId(),
			triggerKey: EventsPipelineTriggerProvider::TRIGGER_BOOKING_CONFIRMED,
			triggerPayload: [
				'site_id' => $booking->getSiteId(),
				'booking_id' => $booking->getId(),
				'booking_number' => $booking->getBookingNumber(),
				'booking_kind' => $booking->getBookingKind(),
				'event_id' => $booking->getEventId(),
				'occurrence_id' => $booking->getOccurrenceId(),
				'resource_id' => $booking->getResourceId(),
				'user_id' => $booking->getUserId(),
				'attendee_name' => $booking->getAttendeeName(),
				'attendee_email' => $booking->getAttendeeEmail(),
				'ticket_count' => $ticketCount,
				'total_minor' => $booking->getTotalMinor(),
				'currency_code' => $booking->getCurrencyCode(),
			],
			idempotencyKey: sprintf('evt_confirmed:%d:%d', $booking->getSiteId(), $booking->getId() ?? 0),
		);
	}

	private function checkAndDispatchLowCapacity(EventOccurrence $occ, EventTicketTier $tier): void
	{
		$avail = $this->holdService->getTierAvailability($occ, $tier);
		$cap = $avail['capacity'];
		$rem = $avail['remaining'];
		if (null === $cap || null === $rem || $cap <= 0) {
			return;
		}
		if (0 === $rem || $rem <= max(5, (int) ceil($cap * 0.1))) {
			$this->pipelineDispatcher?->dispatch(
				siteId: $occ->getSiteId(),
				triggerKey: EventsPipelineTriggerProvider::TRIGGER_CAPACITY_LOW,
				triggerPayload: [
					'site_id' => $occ->getSiteId(),
					'event_id' => $occ->getEventId(),
					'occurrence_id' => $occ->getId(),
					'tier_id' => $tier->getId(),
					'remaining' => $rem,
					'capacity' => $cap,
					'sold_out' => 0 === $rem,
				],
				idempotencyKey: sprintf('evt_cap_low:%d:%d:%d:%d', $occ->getSiteId(), $occ->getId() ?? 0, $tier->getId() ?? 0, $rem),
			);
		}
	}

	private function generateBookingNumber(): string
	{
		return sprintf('BKG-%s-%s', gmdate('Ymd'), strtoupper(bin2hex(random_bytes(3))));
	}

	private function resolveTable(string $baseName): string
	{
		return null !== $this->tableNames ? $this->tableNames->resolve($baseName) : $baseName;
	}
}
