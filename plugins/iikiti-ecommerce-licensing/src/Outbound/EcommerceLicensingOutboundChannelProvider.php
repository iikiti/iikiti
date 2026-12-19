<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;
use iikiti\Extension\EcommerceLicensing\Mail\EcommerceLicensingEmailSenderProvider;

final readonly class EcommerceLicensingOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceLicensingBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$targetSiteId = $siteId ?? 0;
		$channels = [
			EcommerceLicensingEmailSenderProvider::LICENSE_ISSUED => 'Software License Issued Email',
			EcommerceLicensingEmailSenderProvider::LICENSE_REVOKED => 'Software License Revoked Email',
		];

		$out = [];
		foreach ($channels as $key => $name) {
			$out[] = new OutboundChannelDescriptor(
				siteId: $targetSiteId,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				externalKey: $key,
				name: $name,
				scope: 'site',
				enabled: true,
				providerKey: 'email_sender',
				targetSummary: 'Customer email (via iikiti-communications)',
				adminUrl: '#/ecommerce/licenses',
			);
		}

		return $out;
	}
}
