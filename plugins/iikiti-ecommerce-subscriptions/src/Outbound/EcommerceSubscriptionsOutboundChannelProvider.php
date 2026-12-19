<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;
use iikiti\Extension\EcommerceSubscriptions\Mail\EcommerceSubscriptionsEmailSenderProvider;

final readonly class EcommerceSubscriptionsOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceSubscriptionsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$targetSiteId = $siteId ?? 0;
		$channels = [
			EcommerceSubscriptionsEmailSenderProvider::RENEWAL_FAILED => 'Subscription Renewal Failed Email',
			EcommerceSubscriptionsEmailSenderProvider::DUNNING_REMINDER => 'Subscription Dunning Reminder Email',
			EcommerceSubscriptionsEmailSenderProvider::DUNNING_FINAL_WARNING => 'Subscription Final Payment Warning Email',
			EcommerceSubscriptionsEmailSenderProvider::RECOVERED => 'Subscription Recovered Email',
			EcommerceSubscriptionsEmailSenderProvider::SUSPENDED => 'Subscription Suspended Email',
			EcommerceSubscriptionsEmailSenderProvider::EXPIRED => 'Subscription Expired Email',
		];

		$out = [];
		foreach ($channels as $key => $name) {
			$out[] = new OutboundChannelDescriptor(
				siteId: $targetSiteId,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				externalKey: $key,
				name: $name,
				scope: 'site',
				enabled: true,
				providerKey: 'email_sender',
				targetSummary: 'Customer billing email (via iikiti-communications)',
				adminUrl: '#/ecommerce/subscriptions?tab=dunning',
			);
		}

		return $out;
	}
}
