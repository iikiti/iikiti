<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;
use iikiti\Extension\EcommerceBopis\Mail\BopisEmailSenderProvider;

final readonly class BopisOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceBopisBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$targetSiteId = $siteId ?? 0;
		$channels = [
			BopisEmailSenderProvider::PICKUP_CONFIRMED => 'BOPIS Pickup Confirmed Email',
			BopisEmailSenderProvider::PICKUP_READY => 'BOPIS Pickup Ready Email',
			BopisEmailSenderProvider::PICKUP_COMPLETED => 'BOPIS Pickup Completed Email',
			BopisEmailSenderProvider::PICKUP_EXPIRED => 'BOPIS Pickup Expired Email',
			BopisEmailSenderProvider::POS_RECEIPT => 'POS Receipt Email',
		];

		$out = [];
		foreach ($channels as $key => $name) {
			$out[] = new OutboundChannelDescriptor(
				siteId: $targetSiteId,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
				externalKey: $key,
				name: $name,
				scope: 'site',
				enabled: true,
				providerKey: 'email_sender',
				targetSummary: 'Customer email (via iikiti-communications)',
				adminUrl: '#/ecommerce/bopis',
			);
		}

		return $out;
	}
}
