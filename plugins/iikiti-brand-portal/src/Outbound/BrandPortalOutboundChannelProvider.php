<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;

final class BrandPortalOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-brand-portal';
	}

	/**
	 * @return list<OutboundChannelDescriptor>
	 */
	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [
			new OutboundChannelDescriptor(
				siteId: $siteId ?? 0,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: 'iikiti-brand-portal',
				externalKey: 'brand_portal_download_notifications',
				name: 'Brand Portal Download Request Notifications',
				scope: null !== $siteId ? 'local' : 'global',
				enabled: true,
				providerKey: 'email_sender',
				targetSummary: 'Admin notifications and partner approval/rejection emails with expiring download grants.',
				adminUrl: '/brand-portal',
			),
		];
	}
}
