<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationCrowdin\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\Translation\Service\TranslationConnectorBindingService;
use iikiti\Extension\TranslationCrowdin\Connector\CrowdinTranslationConnector;

final readonly class CrowdinOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private TranslationConnectorBindingService $bindings,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return CrowdinTranslationConnector::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		if (null === $siteId || $siteId <= 0) {
			return [];
		}
		$binding = $this->bindings->getBinding($siteId, CrowdinTranslationConnector::KEY);

		return [
			new OutboundChannelDescriptor(
				siteId: $siteId,
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: CrowdinTranslationConnector::PLUGIN_SLUG,
				externalKey: 'crowdin_api',
				name: 'Crowdin TMS API v2',
				scope: 'site',
				enabled: (bool) ($binding['enabled'] ?? false),
				providerKey: CrowdinTranslationConnector::KEY,
				targetSummary: 'api.crowdin.com',
				adminUrl: '/translations',
			),
		];
	}
}
