<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorQuickBooks\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\Extension\ConnectorQuickBooks\Connector\QuickBooksAccountingConnector;
use iikiti\Extension\ConnectorQuickBooks\ConnectorQuickBooksBundle;

final readonly class QuickBooksOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(private ConnectorBindingRepository $bindings)
	{
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorQuickBooksBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$channels = [];
		foreach ($this->bindings->findEnabledByPlugin($siteId, ConnectorQuickBooksBundle::PLUGIN_SLUG) as $binding) {
			$channels[] = new OutboundChannelDescriptor(
				siteId: $binding->getSiteId(),
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: ConnectorQuickBooksBundle::PLUGIN_SLUG,
				externalKey: 'binding:'.(int) $binding->getId(),
				name: $binding->getName(),
				scope: 'site',
				enabled: $binding->isEnabled(),
				providerKey: QuickBooksAccountingConnector::KEY,
				targetSummary: 'QuickBooks Online ('.$binding->getDirection().')',
				adminUrl: '/admin/connectors',
				lastStatus: $binding->getLastStatus(),
			);
		}

		return $channels;
	}
}
