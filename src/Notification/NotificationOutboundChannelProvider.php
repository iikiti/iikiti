<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;

final readonly class NotificationOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function getPluginSlug(): string
	{
		return 'core';
	}

	public function getRegisteredChannels(?int $siteId = null): array
	{
		$sid = $siteId ?? 0;

		return [
			new OutboundChannelDescriptor(
				siteId: $sid,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: 'core',
				externalKey: 'core.notification.email_instant',
				name: 'Notification Instant Email',
				enabled: true,
				targetSummary: NotificationEmailSenderProvider::INSTANT,
			),
			new OutboundChannelDescriptor(
				siteId: $sid,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: 'core',
				externalKey: 'core.notification.email_digest',
				name: 'Notification Digest Email',
				enabled: true,
				targetSummary: NotificationEmailSenderProvider::DIGEST,
			),
		];
	}
}
