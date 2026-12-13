<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorHubSpot\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\Extension\ConnectorHubSpot\Connector\HubSpotCrmConnector;
use iikiti\Extension\ConnectorHubSpot\ConnectorHubSpotBundle;

final readonly class HubSpotOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(private ConnectorBindingRepository $bindings)
	{
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorHubSpotBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$channels = [];
		foreach ($this->bindings->findEnabledByPlugin($siteId, ConnectorHubSpotBundle::PLUGIN_SLUG) as $binding) {
			$channels[] = new OutboundChannelDescriptor(
				siteId: $binding->getSiteId(),
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: ConnectorHubSpotBundle::PLUGIN_SLUG,
				externalKey: 'binding:'.(int) $binding->getId(),
				name: $binding->getName(),
				scope: 'site',
				enabled: $binding->isEnabled(),
				providerKey: HubSpotCrmConnector::KEY,
				targetSummary: 'HubSpot CRM ('.$binding->getDirection().')',
				adminUrl: '/admin/connectors',
				lastStatus: $binding->getLastStatus(),
			);
		}

		return $channels;
	}
}
