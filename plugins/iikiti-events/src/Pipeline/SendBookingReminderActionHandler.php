<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventReminderLog;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Mail\EventsEmailSenderProvider;
use iikiti\Extension\Events\Message\SendEventEmailMessage;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class SendBookingReminderActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private MessageBusInterface $messageBus,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		if ($siteId <= 0 || !$this->activationChecker->isActive(EventsBundle::PLUGIN_SLUG, (string) $siteId)) {
			return PipelineNodeResult::continue(['booking_id' => 0, 'queued' => false, 'reminder_type' => '']);
		}

		$bookingId = isset($context->inputs['booking_id']) ? (int) $context->inputs['booking_id'] : 0;
		$reminderType = is_string($context->inputs['reminder_type'] ?? null) && '' !== trim($context->inputs['reminder_type']) ?
			trim($context->inputs['reminder_type']) :
			(is_string($context->config['reminder_type'] ?? null) ? trim($context->config['reminder_type']) : EventReminderLog::TYPE_CUSTOM);

		/** @var EventBooking|null $booking */
		$booking = $this->entityManager->getRepository(EventBooking::class)->findOneBy([
			'id' => $bookingId,
			'siteId' => $siteId,
		]);
		if (null === $booking) {
			return PipelineNodeResult::continue(['booking_id' => 0, 'queued' => false, 'reminder_type' => $reminderType]);
		}

		$existing = $this->entityManager->getRepository(EventReminderLog::class)->findOneBy([
			'siteId' => $siteId,
			'bookingId' => $bookingId,
			'reminderType' => $reminderType,
		]);
		if (null !== $existing) {
			return PipelineNodeResult::continue(['booking_id' => $bookingId, 'queued' => false, 'reminder_type' => $reminderType]);
		}

		$this->entityManager->persist(new EventReminderLog($siteId, $bookingId, $reminderType));
		$this->entityManager->flush();

		$this->messageBus->dispatch(new SendEventEmailMessage(
			siteId: $siteId,
			bookingId: $bookingId,
			senderKey: EventsEmailSenderProvider::BOOKING_REMINDER,
			dedupeSuffix: $reminderType,
		));
		$this->auditRecorder->record(
			action: 'events_reminder_sent',
			summary: sprintf('Pipeline queued %s reminder for booking %s', $reminderType, $booking->getBookingNumber()),
			objectType: 'events_bookings',
			objectId: $bookingId,
			siteId: $siteId,
			actorType: 'system',
		);

		return PipelineNodeResult::continue([
			'booking_id' => $bookingId,
			'queued' => true,
			'reminder_type' => $reminderType,
		]);
	}
}
