<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorTeams\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\Extension\ConnectorTeams\Connector\TeamsChatConnector;
use iikiti\Extension\ConnectorTeams\ConnectorTeamsBundle;

final readonly class TeamsOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private ConnectorBindingRepository $bindings,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorTeamsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$channels = [];
		foreach ($this->bindings->findEnabledByPlugin($siteId, ConnectorTeamsBundle::PLUGIN_SLUG) as $binding) {
			$channelId = is_string($binding->getConfigJson()['channelId'] ?? null) ? $binding->getConfigJson()['channelId'] : 'webhook';
			$channels[] = new OutboundChannelDescriptor(
				siteId: $binding->getSiteId(),
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: ConnectorTeamsBundle::PLUGIN_SLUG,
				externalKey: 'binding:'.(int) $binding->getId(),
				name: $binding->getName(),
				scope: 'site',
				enabled: $binding->isEnabled(),
				providerKey: TeamsChatConnector::KEY,
				targetSummary: 'Teams '.$channelId,
				adminUrl: '/admin/connectors',
				lastStatus: $binding->getLastStatus(),
			);
		}

		return $channels;
	}
}
