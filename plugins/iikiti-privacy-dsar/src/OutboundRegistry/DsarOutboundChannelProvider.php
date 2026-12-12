<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\OutboundRegistry;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\PrivacyDsar\PrivacyDsarBundle;

final readonly class DsarOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return PrivacyDsarBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$resolvedSiteId = null !== $siteId && $siteId > 0 ? $siteId : 0;

		return [
			new OutboundChannelDescriptor(
				siteId: $resolvedSiteId,
				channelType: 'email',
				pluginSlug: PrivacyDsarBundle::PLUGIN_SLUG,
				externalKey: 'dsar_verification_and_notifications',
				name: 'DSAR Verification & Completion Emails',
				scope: 0 === $resolvedSiteId ? 'global' : 'site',
				enabled: true,
				providerKey: 'symfony_mailer',
				targetSummary: 'Data subject email verification and export-ready notifications',
				adminUrl: '/privacy/dsar',
			),
		];
	}
}
