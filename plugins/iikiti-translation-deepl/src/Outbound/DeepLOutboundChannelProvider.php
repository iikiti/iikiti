<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationDeepL\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\Translation\Service\TranslationConnectorBindingService;
use iikiti\Extension\TranslationDeepL\Connector\DeepLTranslationConnector;

final readonly class DeepLOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private TranslationConnectorBindingService $bindings,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return DeepLTranslationConnector::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		if (null === $siteId || $siteId <= 0) {
			return [];
		}
		$binding = $this->bindings->getBinding($siteId, DeepLTranslationConnector::KEY);

		return [
			new OutboundChannelDescriptor(
				siteId: $siteId,
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: DeepLTranslationConnector::PLUGIN_SLUG,
				externalKey: 'deepl_api',
				name: 'DeepL Translation API v2',
				scope: 'site',
				enabled: (bool) ($binding['enabled'] ?? false),
				providerKey: DeepLTranslationConnector::KEY,
				targetSummary: 'api.deepl.com / api-free.deepl.com',
				adminUrl: '/translations',
			),
		];
	}
}
