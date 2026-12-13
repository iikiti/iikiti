<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSlack\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\Extension\ConnectorSlack\Connector\SlackChatConnector;
use iikiti\Extension\ConnectorSlack\ConnectorSlackBundle;

final readonly class SlackOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private ConnectorBindingRepository $bindings,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorSlackBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$channels = [];
		foreach ($this->bindings->findEnabledByPlugin($siteId, ConnectorSlackBundle::PLUGIN_SLUG) as $binding) {
			$channelId = is_string($binding->getConfigJson()['channelId'] ?? null) ? $binding->getConfigJson()['channelId'] : 'webhook';
			$channels[] = new OutboundChannelDescriptor(
				siteId: $binding->getSiteId(),
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: ConnectorSlackBundle::PLUGIN_SLUG,
				externalKey: 'binding:'.(int) $binding->getId(),
				name: $binding->getName(),
				scope: 'site',
				enabled: $binding->isEnabled(),
				providerKey: SlackChatConnector::KEY,
				targetSummary: 'Slack '.$channelId,
				adminUrl: '/admin/connectors',
				lastStatus: $binding->getLastStatus(),
			);
		}

		return $channels;
	}
}
