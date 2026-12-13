<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSalesforce\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\Extension\ConnectorSalesforce\Connector\SalesforceCrmConnector;
use iikiti\Extension\ConnectorSalesforce\ConnectorSalesforceBundle;

final readonly class SalesforceOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(private ConnectorBindingRepository $bindings)
	{
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorSalesforceBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$channels = [];
		foreach ($this->bindings->findEnabledByPlugin($siteId, ConnectorSalesforceBundle::PLUGIN_SLUG) as $binding) {
			$channels[] = new OutboundChannelDescriptor(
				siteId: $binding->getSiteId(),
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: ConnectorSalesforceBundle::PLUGIN_SLUG,
				externalKey: 'binding:'.(int) $binding->getId(),
				name: $binding->getName(),
				scope: 'site',
				enabled: $binding->isEnabled(),
				providerKey: SalesforceCrmConnector::KEY,
				targetSummary: 'Salesforce CRM ('.$binding->getDirection().')',
				adminUrl: '/admin/connectors',
				lastStatus: $binding->getLastStatus(),
			);
		}

		return $channels;
	}
}
