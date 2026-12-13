<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorXero\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\Extension\ConnectorXero\Connector\XeroAccountingConnector;
use iikiti\Extension\ConnectorXero\ConnectorXeroBundle;

final readonly class XeroOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(private ConnectorBindingRepository $bindings)
	{
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorXeroBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$channels = [];
		foreach ($this->bindings->findEnabledByPlugin($siteId, ConnectorXeroBundle::PLUGIN_SLUG) as $binding) {
			$channels[] = new OutboundChannelDescriptor(
				siteId: $binding->getSiteId(),
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: ConnectorXeroBundle::PLUGIN_SLUG,
				externalKey: 'binding:'.(int) $binding->getId(),
				name: $binding->getName(),
				scope: 'site',
				enabled: $binding->isEnabled(),
				providerKey: XeroAccountingConnector::KEY,
				targetSummary: 'Xero Accounting ('.$binding->getDirection().')',
				adminUrl: '/admin/connectors',
				lastStatus: $binding->getLastStatus(),
			);
		}

		return $channels;
	}
}
