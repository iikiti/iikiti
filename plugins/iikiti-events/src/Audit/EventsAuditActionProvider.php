<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class EventsAuditActionProvider implements AuditActionProviderInterface
{
	/** @return list<string> */
	public function getAuditActions(): array
	{
		return [
			'events_event_created',
			'events_event_updated',
			'events_event_deleted',
			'events_occurrence_cancelled',
			'events_resource_created',
			'events_resource_updated',
			'events_resource_deleted',
			'events_booking_created',
			'events_booking_confirmed',
			'events_booking_deposit_paid',
			'events_booking_cancelled',
			'events_booking_refunded',
			'events_booking_partial_refund',
			'events_booking_expired',
			'events_ticket_checked_in',
			'events_hold_expired_batch',
			'events_reminder_sent',
			'events_roster_exported',
		];
	}
}
