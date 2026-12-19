<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\StaticExport;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\CMS\Repository\Object\StaticExportTargetRepository;

/**
 * Registers all JAMstack deploy-hook targets in the global Outbound Registry.
 */
final readonly class StaticExportOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private StaticExportTargetRepository $targets,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'core-static-export';
	}

	/** @return list<OutboundChannelDescriptor> */
	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		if (null === $siteId || $siteId <= 0) {
			return [];
		}

		$channels = [];
		foreach ($this->targets->findEnabledForSite($siteId) as $target) {
			if ('jamstack_webhook' !== $target->getMode()) {
				continue;
			}
			$channels[] = new OutboundChannelDescriptor(
				siteId: $siteId,
				channelType: OutboundChannelDescriptor::TYPE_WEBHOOK,
				pluginSlug: $this->getPluginSlug(),
				externalKey: 'static_export.target.'.(string) ($target->getId() ?? 0),
				name: '' !== $target->getName() ? $target->getName() : 'Static Export Deploy Hook',
				scope: 'local',
				enabled: $target->isEnabled(),
				providerKey: $target->getProvider(),
				targetSummary: sprintf('JAMstack deploy hook (%s) for site #%d', $target->getProvider(), $siteId),
			);
		}

		return $channels;
	}
}
