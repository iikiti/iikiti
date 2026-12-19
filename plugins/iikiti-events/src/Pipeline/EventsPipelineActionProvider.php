<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\Events\EventsBundle;

final readonly class EventsPipelineActionProvider implements PipelineActionProviderInterface
{
	public const string ACTION_CANCEL_BOOKING = 'events.cancel_booking';
	public const string ACTION_SEND_BOOKING_REMINDER = 'events.send_booking_reminder';
	public const string ACTION_CHECKIN_TICKET = 'events.checkin_ticket';
	public const string ACTION_SYNC_OCCURRENCES = 'events.sync_occurrences';

	public function __construct(
		private CancelBookingActionHandler $cancelHandler,
		private SendBookingReminderActionHandler $reminderHandler,
		private CheckinTicketActionHandler $checkinHandler,
		private SyncOccurrencesActionHandler $syncHandler,
	) {
	}

	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_CANCEL_BOOKING,
				label: 'Cancel Event Booking',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: EventsPipelineTriggerProvider::GROUP,
				description: 'Cancels an event registration or resource booking and releases its capacity hold.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('booking_id', 'Booking ID', 'input', 'number'),
					new PipelineSocketDefinition('booking_number', 'Booking Number', 'input', 'string'),
					new PipelineSocketDefinition('reason', 'Reason', 'input', 'string'),
					new PipelineSocketDefinition('notify_attendee', 'Notify Attendee', 'input', 'boolean'),
				],
				outputSockets: [
					new PipelineSocketDefinition('booking_id', 'Booking ID', 'output', 'number'),
					new PipelineSocketDefinition('state', 'State', 'output', 'string'),
					new PipelineSocketDefinition('cancelled', 'Cancelled', 'output', 'boolean'),
				],
				configSchema: [
					'reason' => ['type' => 'string', 'label' => 'Default Reason', 'default' => 'Cancelled by pipeline'],
					'notify_attendee' => ['type' => 'boolean', 'label' => 'Send Cancellation Email', 'default' => true],
				],
			),
			new PipelineActionDescriptor(
				key: self::ACTION_SEND_BOOKING_REMINDER,
				label: 'Send Booking Reminder',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: EventsPipelineTriggerProvider::GROUP,
				description: 'Queues an idempotent event/booking reminder email with an .ics attachment.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('booking_id', 'Booking ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('reminder_type', 'Reminder Type', 'input', 'string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('booking_id', 'Booking ID', 'output', 'number'),
					new PipelineSocketDefinition('queued', 'Queued', 'output', 'boolean'),
					new PipelineSocketDefinition('reminder_type', 'Reminder Type', 'output', 'string'),
				],
				configSchema: [
					'reminder_type' => ['type' => 'string', 'label' => 'Reminder Type Key', 'default' => 'custom'],
				],
				isOutboundChannel: true,
				outboundChannelType: 'email',
			),
			new PipelineActionDescriptor(
				key: self::ACTION_CHECKIN_TICKET,
				label: 'Check In Ticket',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: EventsPipelineTriggerProvider::GROUP,
				description: 'Checks in an event ticket by ID or human-readable code.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('ticket_id', 'Ticket ID', 'input', 'number'),
					new PipelineSocketDefinition('ticket_code', 'Ticket Code', 'input', 'string'),
					new PipelineSocketDefinition('expected_occurrence_id', 'Expected Occurrence ID', 'input', 'number'),
					new PipelineSocketDefinition('device_label', 'Device Label', 'input', 'string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('ticket_id', 'Ticket ID', 'output', 'number'),
					new PipelineSocketDefinition('outcome', 'Outcome', 'output', 'string'),
					new PipelineSocketDefinition('checked_in_at', 'Checked In At', 'output', 'string'),
				],
			),
			new PipelineActionDescriptor(
				key: self::ACTION_SYNC_OCCURRENCES,
				label: 'Sync Event Occurrences',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: EventsPipelineTriggerProvider::GROUP,
				description: 'Re-expands recurring RFC 5545 occurrences for an event while preserving overrides.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('event_id', 'Event ID', 'input', 'number', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('event_id', 'Event ID', 'output', 'number'),
					new PipelineSocketDefinition('synced_count', 'Synced Count', 'output', 'number'),
				],
			),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			self::ACTION_CANCEL_BOOKING => $this->cancelHandler,
			self::ACTION_SEND_BOOKING_REMINDER => $this->reminderHandler,
			self::ACTION_CHECKIN_TICKET => $this->checkinHandler,
			self::ACTION_SYNC_OCCURRENCES => $this->syncHandler,
			default => null,
		};
	}
}
