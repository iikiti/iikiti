<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;

final readonly class TranslationOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-translation';
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		if (null === $siteId || $siteId <= 0) {
			return [];
		}

		return [
			new OutboundChannelDescriptor(
				siteId: $siteId,
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: 'iikiti-translation',
				externalKey: 'ai_draft_translation',
				name: 'AI Draft Translation (via iikiti-ai-authoring)',
				scope: 'site',
				enabled: true,
				providerKey: 'ai_draft',
				targetSummary: 'Application-level AI Authoring LLM provider',
				adminUrl: '/translations',
			),
		];
	}
}
