<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\OutboundRegistry;

use iikiti\CMS\OutboundRegistry\OutboundChannelAssignmentDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Mail\EventsEmailSenderProvider;

final readonly class EventsOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function getPluginSlug(): string
	{
		return EventsBundle::PLUGIN_SLUG;
	}

	public function getRegisteredChannels(?int $siteId = null): array
	{
		$scopeSiteId = $siteId ?? 0;

		return [
			new OutboundChannelDescriptor(
				siteId: $scopeSiteId,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: EventsBundle::PLUGIN_SLUG,
				externalKey: 'events:transactional_mail',
				name: 'Events & Bookings Transactional Emails',
				scope: null === $siteId ? 'global' : 'local',
				enabled: true,
				providerKey: 'email_sender',
				targetSummary: 'Confirmations, deposit receipts, reminders, and cancellations with .ics attachments',
				adminUrl: '/events/bookings',
				assignments: [
					new OutboundChannelAssignmentDescriptor(
						siteId: $scopeSiteId,
						assignedToType: 'email_sender',
						assignedToId: EventsEmailSenderProvider::BOOKING_CONFIRMATION,
						assignedToLabel: 'Booking Confirmation (.ics)',
						assignedToUrl: '/events/bookings',
						enabled: true,
					),
					new OutboundChannelAssignmentDescriptor(
						siteId: $scopeSiteId,
						assignedToType: 'email_sender',
						assignedToId: EventsEmailSenderProvider::DEPOSIT_RECEIPT,
						assignedToLabel: 'Deposit Receipt',
						assignedToUrl: '/events/bookings',
						enabled: true,
					),
					new OutboundChannelAssignmentDescriptor(
						siteId: $scopeSiteId,
						assignedToType: 'email_sender',
						assignedToId: EventsEmailSenderProvider::BOOKING_REMINDER,
						assignedToLabel: 'Booking Reminder (.ics)',
						assignedToUrl: '/events/bookings',
						enabled: true,
					),
					new OutboundChannelAssignmentDescriptor(
						siteId: $scopeSiteId,
						assignedToType: 'email_sender',
						assignedToId: EventsEmailSenderProvider::BOOKING_CANCELLED,
						assignedToLabel: 'Booking Cancelled (.ics CANCEL)',
						assignedToUrl: '/events/bookings',
						enabled: true,
					),
				],
			),
		];
	}
}
