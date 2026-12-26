<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;

/**
 * Registers the configured embedding provider endpoint with the global Outbound Registry.
 */
final readonly class SemanticSearchOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private SemanticSearchConfigResolver $configResolver,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return SemanticSearchConfig::PLUGIN_SLUG;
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
				pluginSlug: SemanticSearchConfig::PLUGIN_SLUG,
				externalKey: 'embedding_provider',
				name: sprintf('Semantic Search Embeddings (%s)', $config->provider),
				scope: 'global',
				enabled: $config->isConfigured(),
				providerKey: $config->provider,
				targetSummary: is_string($host) ? $host.' ('.$config->model.')' : $config->model,
				adminUrl: '/semantic-search',
			),
		];
	}
}
