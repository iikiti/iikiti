<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\Events\EventsBundle;

final class EventsEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string BOOKING_CONFIRMATION = 'events.booking_confirmation';
	public const string DEPOSIT_RECEIPT = 'events.deposit_receipt';
	public const string BOOKING_REMINDER = 'events.booking_reminder';
	public const string BOOKING_CANCELLED = 'events.booking_cancelled';

	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::BOOKING_CONFIRMATION,
				label: 'Event Booking Confirmation',
				ownerPlugin: EventsBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'bookingNumber' => ['type' => 'string', 'label' => 'Booking Number', 'required' => true],
					'attendeeName' => ['type' => 'string', 'label' => 'Attendee Name', 'required' => true],
					'title' => ['type' => 'string', 'label' => 'Event or Resource Title', 'required' => true],
					'startAt' => ['type' => 'string', 'label' => 'Start Date/Time', 'required' => false],
					'ticketCodes' => ['type' => 'string', 'label' => 'Ticket Codes', 'required' => false],
				],
				defaultSubject: 'Booking confirmed: {{ title }} ({{ bookingNumber }})',
				defaultTextTemplate: '@Events/mail/booking_confirmation.txt.twig',
				sampleContext: [
					'bookingNumber' => 'EVT-2026-0001',
					'attendeeName' => 'Jane Doe',
					'title' => 'Annual Architecture Summit',
					'startAt' => '2026-12-22 14:00 UTC',
					'ticketCodes' => 'EVT-8F3K-29QW',
				],
			),
			new EmailSenderDescriptor(
				key: self::DEPOSIT_RECEIPT,
				label: 'Event Deposit Receipt',
				ownerPlugin: EventsBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'bookingNumber' => ['type' => 'string', 'label' => 'Booking Number', 'required' => true],
					'attendeeName' => ['type' => 'string', 'label' => 'Attendee Name', 'required' => true],
					'title' => ['type' => 'string', 'label' => 'Event Title', 'required' => true],
					'amountPaid' => ['type' => 'string', 'label' => 'Deposit Paid', 'required' => true],
					'balanceDue' => ['type' => 'string', 'label' => 'Balance Due', 'required' => true],
				],
				defaultSubject: 'Deposit received for {{ title }} ({{ bookingNumber }})',
				defaultTextTemplate: '@Events/mail/deposit_receipt.txt.twig',
				sampleContext: [
					'bookingNumber' => 'EVT-2026-0001',
					'attendeeName' => 'Jane Doe',
					'title' => 'Workshop Series',
					'amountPaid' => 'USD 50.00',
					'balanceDue' => 'USD 150.00',
				],
			),
			new EmailSenderDescriptor(
				key: self::BOOKING_REMINDER,
				label: 'Event Booking Reminder',
				ownerPlugin: EventsBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'bookingNumber' => ['type' => 'string', 'label' => 'Booking Number', 'required' => true],
					'attendeeName' => ['type' => 'string', 'label' => 'Attendee Name', 'required' => true],
					'title' => ['type' => 'string', 'label' => 'Event or Resource Title', 'required' => true],
					'startAt' => ['type' => 'string', 'label' => 'Start Date/Time', 'required' => true],
				],
				defaultSubject: 'Reminder: {{ title }} starts soon ({{ bookingNumber }})',
				defaultTextTemplate: '@Events/mail/booking_reminder.txt.twig',
				sampleContext: [
					'bookingNumber' => 'EVT-2026-0001',
					'attendeeName' => 'Jane Doe',
					'title' => 'Annual Architecture Summit',
					'startAt' => '2026-12-22 14:00 UTC',
				],
			),
			new EmailSenderDescriptor(
				key: self::BOOKING_CANCELLED,
				label: 'Event Booking Cancelled',
				ownerPlugin: EventsBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'bookingNumber' => ['type' => 'string', 'label' => 'Booking Number', 'required' => true],
					'attendeeName' => ['type' => 'string', 'label' => 'Attendee Name', 'required' => true],
					'title' => ['type' => 'string', 'label' => 'Event or Resource Title', 'required' => true],
					'reason' => ['type' => 'string', 'label' => 'Cancellation Reason', 'required' => false],
				],
				defaultSubject: 'Booking cancelled: {{ title }} ({{ bookingNumber }})',
				defaultTextTemplate: '@Events/mail/booking_cancelled.txt.twig',
				sampleContext: [
					'bookingNumber' => 'EVT-2026-0001',
					'attendeeName' => 'Jane Doe',
					'title' => 'Annual Architecture Summit',
					'reason' => 'Requested by attendee',
				],
			),
		];
	}
}
