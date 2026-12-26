<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfigResolver;

/**
 * Registers the configured AI authoring & complement-suggestion LLM endpoint
 * with the global Outbound Registry.
 */
final readonly class AiAuthoringOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private AiAuthoringConfigResolver $configResolver,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return AiAuthoringConfig::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		if (null !== $siteId && $siteId > 0) {
			return [];
		}

		$config = $this->configResolver->resolve();
		$host = null;
		try {
			$host = new \Uri\WhatWg\Url($config->resolvedEndpoint())->getAsciiHost();
		} catch (\Throwable) {
		}

		return [
			new OutboundChannelDescriptor(
				siteId: 0,
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: AiAuthoringConfig::PLUGIN_SLUG,
				externalKey: 'llm_provider',
				name: sprintf('AI Authoring & Suggestions (%s)', $config->provider),
				scope: 'global',
				enabled: $config->enabled,
				providerKey: $config->provider,
				targetSummary: is_string($host) ? $host.' ('.$config->model.')' : $config->model,
				adminUrl: '/ai-authoring',
			),
		];
	}
}
