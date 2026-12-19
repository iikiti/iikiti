<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Events\Entity\EventReminderLog;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Mail\EventsEmailSenderProvider;
use iikiti\Extension\Events\Message\SendEventEmailMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('15 minutes', schedule: 'default')]
final readonly class SendEventRemindersTask
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private MessageBusInterface $messageBus,
		private AuditRecorder $auditRecorder,
		private DatabaseTableNameResolver $tableNames,
		private PluginActivationChecker $activationChecker,
	) {
	}

	public function __invoke(): void
	{
		$this->sendDueReminders();
	}

	public function sendDueReminders(?\DateTimeImmutable $nowUtc = null, int $limit = 100): int
	{
		$utc = new \DateTimeZone('UTC');
		$now = ($nowUtc ?? new \DateTimeImmutable('now', $utc))->setTimezone($utc);

		$sent = 0;
		$sent += $this->dispatchWindow($now->modify('+23 hours'), $now->modify('+25 hours'), EventReminderLog::TYPE_24H, $limit);
		$sent += $this->dispatchWindow($now->modify('+1 hour'), $now->modify('+3 hours'), EventReminderLog::TYPE_2H, $limit);

		return $sent;
	}

	private function dispatchWindow(\DateTimeImmutable $from, \DateTimeImmutable $to, string $reminderType, int $limit): int
	{
		$conn = $this->entityManager->getConnection();
		$bookingsTable = $this->tableNames->resolve('events_bookings');
		$remindersTable = $this->tableNames->resolve('events_reminders');

		$rows = $conn->fetchAllAssociative(
			sprintf(
				"SELECT b.id, b.site_id
				 FROM %s b
				 LEFT JOIN %s r ON r.booking_id = b.id AND r.reminder_type = :type
				 WHERE b.state IN ('confirmed', 'deposit_paid')
				   AND b.slot_start_at BETWEEN :from AND :to
				   AND r.id IS NULL
				 LIMIT :lim",
				$bookingsTable,
				$remindersTable,
			),
			[
				'type' => $reminderType,
				'from' => $from->format('Y-m-d H:i:s'),
				'to' => $to->format('Y-m-d H:i:s'),
				'lim' => max(1, min(500, $limit)),
			],
		);

		$count = 0;
		$sentAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

		foreach ($rows as $row) {
			$bookingId = (int) $row['id'];
			$siteId = (int) $row['site_id'];
			if (!$this->activationChecker->isActive(EventsBundle::PLUGIN_SLUG, (string) $siteId)) {
				continue;
			}

			// Atomic claim via ON CONFLICT DO NOTHING so overlapping workers never close EntityManager.
			$claimedId = $conn->fetchOne(
				sprintf(
					'INSERT INTO %s (site_id, booking_id, reminder_type, sent_at)
					 VALUES (:siteId, :bookingId, :type, :sentAt)
					 ON CONFLICT (booking_id, reminder_type) DO NOTHING
					 RETURNING id',
					$remindersTable,
				),
				[
					'siteId' => $siteId,
					'bookingId' => $bookingId,
					'type' => $reminderType,
					'sentAt' => $sentAt,
				],
			);
			if (false === $claimedId || null === $claimedId) {
				continue;
			}

			$this->messageBus->dispatch(new SendEventEmailMessage(
				siteId: $siteId,
				bookingId: $bookingId,
				senderKey: EventsEmailSenderProvider::BOOKING_REMINDER,
				dedupeSuffix: $reminderType,
			));
			$this->auditRecorder->record(
				summary: sprintf('Queued %s reminder for booking #%d', $reminderType, $bookingId),
				action: 'events_reminder_sent',
				objectType: 'events_bookings',
				objectId: $bookingId,
				siteId: $siteId,
				actorType: 'system',
			);
			++$count;
		}

		return $count;
	}
}
