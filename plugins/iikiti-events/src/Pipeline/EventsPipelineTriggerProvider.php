<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\Events\EventsBundle;

final class EventsPipelineTriggerProvider implements PipelineTriggerProviderInterface
{
	public const string GROUP = 'Events & Bookings';

	public const string TRIGGER_BOOKING_CREATED = 'events.booking.created';
	public const string TRIGGER_BOOKING_CONFIRMED = 'events.booking.confirmed';
	public const string TRIGGER_BOOKING_DEPOSIT_PAID = 'events.booking.deposit_paid';
	public const string TRIGGER_BOOKING_CANCELLED = 'events.booking.cancelled';
	public const string TRIGGER_TICKET_CHECKED_IN = 'events.ticket.checked_in';
	public const string TRIGGER_OCCURRENCE_CANCELLED = 'events.occurrence.cancelled';
	public const string TRIGGER_CAPACITY_LOW = 'events.capacity.low';

	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_BOOKING_CREATED,
				label: 'Booking Created',
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a new event registration or resource booking is created (no raw guest/check-in tokens emitted).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('booking_id', 'Booking ID', 'output', 'number'),
					new PipelineSocketDefinition('booking_number', 'Booking Number', 'output', 'string'),
					new PipelineSocketDefinition('booking_kind', 'Booking Kind', 'output', 'string'),
					new PipelineSocketDefinition('event_id', 'Event ID', 'output', 'number'),
					new PipelineSocketDefinition('occurrence_id', 'Occurrence ID', 'output', 'number'),
					new PipelineSocketDefinition('resource_id', 'Resource ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('attendee_name', 'Attendee Name', 'output', 'string'),
					new PipelineSocketDefinition('attendee_email', 'Attendee Email', 'output', 'string'),
					new PipelineSocketDefinition('state', 'State', 'output', 'string'),
					new PipelineSocketDefinition('total_minor', 'Total (Minor Units)', 'output', 'number'),
					new PipelineSocketDefinition('deposit_due_minor', 'Deposit Due (Minor Units)', 'output', 'number'),
					new PipelineSocketDefinition('currency_code', 'Currency Code', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_BOOKING_CONFIRMED,
				label: 'Booking Confirmed',
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a free, paid, or balance-settled booking reaches confirmed state.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('booking_id', 'Booking ID', 'output', 'number'),
					new PipelineSocketDefinition('booking_number', 'Booking Number', 'output', 'string'),
					new PipelineSocketDefinition('booking_kind', 'Booking Kind', 'output', 'string'),
					new PipelineSocketDefinition('event_id', 'Event ID', 'output', 'number'),
					new PipelineSocketDefinition('occurrence_id', 'Occurrence ID', 'output', 'number'),
					new PipelineSocketDefinition('resource_id', 'Resource ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('attendee_name', 'Attendee Name', 'output', 'string'),
					new PipelineSocketDefinition('attendee_email', 'Attendee Email', 'output', 'string'),
					new PipelineSocketDefinition('ticket_count', 'Ticket Count', 'output', 'number'),
					new PipelineSocketDefinition('total_minor', 'Total (Minor Units)', 'output', 'number'),
					new PipelineSocketDefinition('currency_code', 'Currency Code', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_BOOKING_DEPOSIT_PAID,
				label: 'Booking Deposit Paid',
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a deposit payment is captured for a deposit-backed booking.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('booking_id', 'Booking ID', 'output', 'number'),
					new PipelineSocketDefinition('booking_number', 'Booking Number', 'output', 'string'),
					new PipelineSocketDefinition('event_id', 'Event ID', 'output', 'number'),
					new PipelineSocketDefinition('occurrence_id', 'Occurrence ID', 'output', 'number'),
					new PipelineSocketDefinition('user_id', 'User ID', 'output', 'number'),
					new PipelineSocketDefinition('attendee_email', 'Attendee Email', 'output', 'string'),
					new PipelineSocketDefinition('amount_paid_minor', 'Amount Paid (Minor Units)', 'output', 'number'),
					new PipelineSocketDefinition('balance_due_minor', 'Balance Due (Minor Units)', 'output', 'number'),
					new PipelineSocketDefinition('currency_code', 'Currency Code', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_BOOKING_CANCELLED,
				label: 'Booking Cancelled',
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a booking is cancelled or refunded.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('booking_id', 'Booking ID', 'output', 'number'),
					new PipelineSocketDefinition('booking_number', 'Booking Number', 'output', 'string'),
					new PipelineSocketDefinition('booking_kind', 'Booking Kind', 'output', 'string'),
					new PipelineSocketDefinition('event_id', 'Event ID', 'output', 'number'),
					new PipelineSocketDefinition('occurrence_id', 'Occurrence ID', 'output', 'number'),
					new PipelineSocketDefinition('resource_id', 'Resource ID', 'output', 'number'),
					new PipelineSocketDefinition('state', 'State', 'output', 'string'),
					new PipelineSocketDefinition('reason', 'Reason', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_TICKET_CHECKED_IN,
				label: 'Ticket Checked In',
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when an attendee ticket is successfully checked in (omits raw check-in token and hash).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('ticket_id', 'Ticket ID', 'output', 'number'),
					new PipelineSocketDefinition('ticket_code', 'Ticket Code', 'output', 'string'),
					new PipelineSocketDefinition('booking_id', 'Booking ID', 'output', 'number'),
					new PipelineSocketDefinition('event_id', 'Event ID', 'output', 'number'),
					new PipelineSocketDefinition('occurrence_id', 'Occurrence ID', 'output', 'number'),
					new PipelineSocketDefinition('tier_id', 'Tier ID', 'output', 'number'),
					new PipelineSocketDefinition('holder_name', 'Holder Name', 'output', 'string'),
					new PipelineSocketDefinition('holder_email', 'Holder Email', 'output', 'string'),
					new PipelineSocketDefinition('checked_in_by_user_id', 'Checked In By User ID', 'output', 'number'),
					new PipelineSocketDefinition('checked_in_at', 'Checked In At', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_OCCURRENCE_CANCELLED,
				label: 'Event Occurrence Cancelled',
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when an event occurrence is cancelled.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('event_id', 'Event ID', 'output', 'number'),
					new PipelineSocketDefinition('occurrence_id', 'Occurrence ID', 'output', 'number'),
					new PipelineSocketDefinition('occurrence_key', 'Occurrence Key', 'output', 'string'),
					new PipelineSocketDefinition('start_at', 'Start At', 'output', 'string'),
					new PipelineSocketDefinition('affected_booking_count', 'Affected Booking Count', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_CAPACITY_LOW,
				label: 'Event Capacity Low / Sold Out',
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when remaining capacity for a ticket tier drops to or below threshold (or sells out).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('event_id', 'Event ID', 'output', 'number'),
					new PipelineSocketDefinition('occurrence_id', 'Occurrence ID', 'output', 'number'),
					new PipelineSocketDefinition('tier_id', 'Tier ID', 'output', 'number'),
					new PipelineSocketDefinition('remaining', 'Remaining', 'output', 'number'),
					new PipelineSocketDefinition('capacity', 'Capacity', 'output', 'number'),
					new PipelineSocketDefinition('sold_out', 'Sold Out', 'output', 'boolean'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}
}
