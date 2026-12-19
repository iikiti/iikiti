<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Events\Integration;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Export\Condition\ConditionTreeParser;
use iikiti\CMS\Export\Contract\ExportRequest;
use iikiti\CMS\Export\TabularExportFormat;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\Entity\EventTicket;
use iikiti\Extension\Events\Entity\EventTicketTier;
use iikiti\Extension\Events\Export\EventAttendeesExportProvider;
use iikiti\Extension\Events\Export\EventsExportProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EventsExportIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private DatabaseTableNameResolver $tables;
	private int $siteId = 1;
	/** @var list<int> */
	private array $createdObjectIds = [];
	/** @var list<int> */
	private array $createdBookingIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$this->em = self::getContainer()->get(EntityManagerInterface::class);
		$this->tables = self::getContainer()->get(DatabaseTableNameResolver::class);
	}

	protected function tearDown(): void
	{
		$conn = $this->em->getConnection();
		foreach ($this->createdBookingIds as $id) {
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE booking_id = :id', $this->tables->resolve('events_tickets')), ['id' => $id]);
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('events_bookings')), ['id' => $id]);
		}
		foreach ($this->createdObjectIds as $id) {
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE event_id = :id', $this->tables->resolve('events_ticket_tiers')), ['id' => $id]);
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE event_id = :id', $this->tables->resolve('events_occurrences')), ['id' => $id]);
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :id', $this->tables->resolve('object_properties')), ['id' => $id]);
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $this->tables->resolve('object_identity')), ['id' => $id]);
		}
		parent::tearDown();
	}

	public function testEventsAndAttendeesProvidersExportCorrectRowsAndExcludeSecrets(): void
	{
		$suffix = bin2hex(random_bytes(4));
		$event = new Event();
		$event->setSiteId($this->siteId);
		$event->setSlug('evt-exp-'.$suffix);
		$event->setTitle('Export Summit '.$suffix);
		$event->setTimezone('UTC');
		$event->setIsPublished(true);
		$event->setStartAt(new \DateTimeImmutable('2026-12-28T10:00:00Z'));
		$event->setEndAt(new \DateTimeImmutable('2026-12-28T12:00:00Z'));
		$this->em->persist($event);
		$this->em->flush();
		$eventId = (int) $event->getId();
		$this->createdObjectIds[] = $eventId;

		$occ = new EventOccurrence(
			$this->siteId,
			$eventId,
			'20261228T100000Z',
			new \DateTimeImmutable('2026-12-28T10:00:00Z'),
			new \DateTimeImmutable('2026-12-28T12:00:00Z'),
		);
		$this->em->persist($occ);

		$tier = new EventTicketTier($this->siteId, $eventId, 'ga', 'General Admission', EventTicketTier::KIND_PAID, 5000, 'USD');
		$this->em->persist($tier);
		$this->em->flush();

		$bookingWithTicket = new EventBooking($this->siteId, 'BK-TKT-'.$suffix, EventBooking::KIND_EVENT_REGISTRATION, 'Booker One', 'booker1@example.com', 5000, 'USD');
		$bookingWithTicket->setEventId($eventId);
		$bookingWithTicket->setOccurrenceId((int) $occ->getId());
		$bookingWithTicket->setState(EventBooking::STATE_DEPOSIT_PAID);
		$bookingWithTicket->setAmountPaidMinor(2000);
		$this->em->persist($bookingWithTicket);

		$bookingOnly = new EventBooking($this->siteId, 'BK-ONLY-'.$suffix, EventBooking::KIND_EVENT_REGISTRATION, 'Pending Guest', 'pending@example.com', 5000, 'USD');
		$bookingOnly->setEventId($eventId);
		$bookingOnly->setOccurrenceId((int) $occ->getId());
		$bookingOnly->setState(EventBooking::STATE_AWAITING_PAYMENT);
		$this->em->persist($bookingOnly);

		$resourceBooking = new EventBooking($this->siteId, 'BK-RES-'.$suffix, EventBooking::KIND_RESOURCE_BOOKING, 'Room User', 'room@example.com', 1000, 'USD');
		$resourceBooking->setState(EventBooking::STATE_CONFIRMED);
		$this->em->persist($resourceBooking);
		$this->em->flush();

		$this->createdBookingIds[] = (int) $bookingWithTicket->getId();
		$this->createdBookingIds[] = (int) $bookingOnly->getId();
		$this->createdBookingIds[] = (int) $resourceBooking->getId();

		$ticket = new EventTicket(
			$this->siteId,
			(int) $bookingWithTicket->getId(),
			$eventId,
			(int) $occ->getId(),
			(int) $tier->getId(),
			'TKT-'.$suffix,
			'Holder Alice',
			'alice@example.com',
			hash('sha256', 'secret-token-'.$suffix),
		);
		$this->em->persist($ticket);
		$this->em->flush();

		/** @var EventsExportProvider $eventsProvider */
		$eventsProvider = self::getContainer()->get(EventsExportProvider::class);
		$eventsResult = $eventsProvider->export(new ExportRequest(
			datasetKey: EventsExportProvider::DATASET_KEY,
			siteId: $this->siteId,
			format: TabularExportFormat::Json,
			mode: ExportRequest::MODE_SELECTED,
			selectedIds: [$eventId],
			columns: ['id', 'title', 'occurrences_count', 'tiers_count', 'active_bookings_count', 'tickets_issued_count'],
		));
		self::assertSame(1, $eventsResult->rowCount);
		self::assertSame([$eventId, 'Export Summit '.$suffix, 1, 1, 1, 1], $eventsResult->rows[0]);

		/** @var EventAttendeesExportProvider $attendeesProvider */
		$attendeesProvider = self::getContainer()->get(EventAttendeesExportProvider::class);
		/** @var ConditionTreeParser $parser */
		$parser = self::getContainer()->get(ConditionTreeParser::class);
		$attendeesDef = $attendeesProvider->getDatasets($this->siteId)[0];

		// Verify token hashes are never exposed in dataset metadata.
		$fieldKeys = array_map(static fn ($f): string => $f->key, $attendeesDef->fields);
		self::assertNotContains('checkin_token_hash', $fieldKeys);
		self::assertNotContains('guest_access_token_hash', $fieldKeys);

		// Selection mode is keyed by booking_id; resource_booking is excluded.
		$selectedAttendees = $attendeesProvider->export(new ExportRequest(
			datasetKey: EventAttendeesExportProvider::DATASET_KEY,
			siteId: $this->siteId,
			format: TabularExportFormat::Json,
			mode: ExportRequest::MODE_SELECTED,
			selectedIds: [(int) $bookingWithTicket->getId(), (int) $bookingOnly->getId(), (int) $resourceBooking->getId()],
			columns: ['row_type', 'event_title', 'attendee_name', 'booking_balance_due_minor'],
		));
		self::assertSame(2, $selectedAttendees->rowCount);
		$rowTypes = array_column($selectedAttendees->rows, 0);
		self::assertContains('ticket', $rowTypes);
		self::assertContains('booking_only', $rowTypes);
		// Verify balance_due_minor computed correctly (5000 - 2000 = 3000) for the deposit booking.
		foreach ($selectedAttendees->rows as $row) {
			if ('ticket' === $row[0]) {
				self::assertSame('Export Summit '.$suffix, $row[1]);
				self::assertSame('Holder Alice', $row[2]);
				self::assertSame(3000, $row[3]);
			}
		}

		// Filtering by ticket_status intentionally excludes booking_only rows.
		$ticketFilter = $parser->parse([
			'combinator' => 'and',
			'items' => [
				['field' => 'event_id', 'operator' => 'eq', 'value' => $eventId],
				['field' => 'ticket_status', 'operator' => 'eq', 'value' => EventTicket::STATUS_ISSUED],
			],
		], $attendeesDef);
		$issuedOnly = $attendeesProvider->export(new ExportRequest(
			datasetKey: EventAttendeesExportProvider::DATASET_KEY,
			siteId: $this->siteId,
			format: TabularExportFormat::Csv,
			mode: ExportRequest::MODE_FILTERED,
			conditions: $ticketFilter,
			columns: ['row_type', 'ticket_code'],
		));
		self::assertSame(1, $issuedOnly->rowCount);
		self::assertSame('ticket', $issuedOnly->rows[0][0]);
		self::assertSame(strtoupper('TKT-'.$suffix), $issuedOnly->rows[0][1]);
	}
}
