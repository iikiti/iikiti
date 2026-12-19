<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Mail\EmailAttachment;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\Entity\EventTicket;
use iikiti\Extension\Events\Message\SendEventEmailMessage;
use iikiti\Extension\Events\Service\IcsCalendarBuilder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

#[AsMessageHandler]
final readonly class SendEventEmailMessageHandler
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private EmailSenderInterface $emailSender,
		private IcsCalendarBuilder $icsBuilder,
	) {
	}

	public function __invoke(SendEventEmailMessage $message): void
	{
		$booking = $this->entityManager->find(EventBooking::class, $message->bookingId);
		if (null === $booking || $booking->getSiteId() !== $message->siteId) {
			return;
		}

		$siteId = $message->siteId;
		$title = $booking->getBookingNumber();
		$location = '';
		$startAt = $booking->getSlotStartAt();
		$endAt = $booking->getSlotEndAt();

		if (null !== $booking->getEventId()) {
			$event = $this->entityManager->find(Event::class, $booking->getEventId());
			if (null !== $event && (int) $event->getSiteId() === $siteId) {
				$title = $event->getTitle();
				$location = $event->getVenueName() ?? $event->getOnlineUrl() ?? '';
				$startAt ??= $event->getStartAt();
				$endAt ??= $event->getEndAt();
			}
		}
		if (null !== $booking->getOccurrenceId()) {
			$occ = $this->entityManager->find(EventOccurrence::class, $booking->getOccurrenceId());
			if (null !== $occ && $occ->getSiteId() === $siteId) {
				$startAt = $occ->getStartAt();
				$endAt = $occ->getEndAt();
				$location = $occ->getVenueOverride() ?? $occ->getOnlineUrlOverride() ?? $location;
			}
		}
		if (null !== $booking->getResourceId()) {
			$resource = $this->entityManager->find(BookableResource::class, $booking->getResourceId());
			if (null !== $resource && (int) $resource->getSiteId() === $siteId) {
				$title = $resource->getName();
			}
		}

		/** @var list<EventTicket> $tickets */
		$tickets = $this->entityManager->getRepository(EventTicket::class)->findBy([
			'siteId' => $siteId,
			'bookingId' => $booking->getId(),
		]);
		$ticketCodes = implode(', ', array_map(static fn (EventTicket $t): string => $t->getTicketCode(), $tickets));

		$site = $this->entityManager->find(Site::class, $siteId);
		$rawDomain = $site instanceof Site ? $site->getProperties()->get('domain')?->getValue() : null;
		$host = is_string($rawDomain) && '' !== trim($rawDomain) ? trim($rawDomain) : 'localhost';

		$attachments = [];
		if ($message->includeIcs && null !== $startAt && null !== $endAt) {
			$ics = $this->icsBuilder->buildForBooking(
				booking: $booking,
				title: $title,
				startAtUtc: $startAt,
				endAtUtc: $endAt,
				host: $host,
				location: $location,
				cancel: $message->cancelIcs,
			);
			$attachments[] = new EmailAttachment(
				body: $ics,
				filename: sprintf('%s.ics', strtolower($booking->getBookingNumber())),
				contentType: 'text/calendar; charset=utf-8',
			);
		}

		$context = [
			'bookingNumber' => $booking->getBookingNumber(),
			'attendeeName' => $booking->getAttendeeName(),
			'title' => $title,
			'startAt' => null !== $startAt ? $startAt->format('Y-m-d H:i').' UTC' : '',
			'ticketCodes' => $ticketCodes,
			'reason' => $message->reason,
			'amountPaid' => sprintf('%s %.2f', $booking->getCurrencyCode(), $booking->getAmountPaidMinor() / 100),
			'balanceDue' => sprintf('%s %.2f', $booking->getCurrencyCode(), $booking->getBalanceDueMinor() / 100),
		];

		$idempotencyKey = sprintf(
			'evt_mail:%s:%d%s',
			$message->senderKey,
			$booking->getId() ?? 0,
			'' !== $message->dedupeSuffix ? ':'.$message->dedupeSuffix : '',
		);

		$this->emailSender->send(new OutboundEmail(
			senderKey: $message->senderKey,
			siteId: $siteId,
			recipients: [new Address($booking->getAttendeeEmail(), $booking->getAttendeeName())],
			context: $context,
			idempotencyKey: $idempotencyKey,
			attachments: $attachments,
		));
	}
}
