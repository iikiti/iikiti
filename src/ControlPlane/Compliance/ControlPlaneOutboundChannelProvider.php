<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Compliance;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;

/**
 * Registers Control Plane <-> Remote Site Runtime outbound communication channels.
 */
final class ControlPlaneOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function getPluginSlug(): string
	{
		return 'core';
	}

	/**
	 * @return list<OutboundChannelDescriptor>
	 */
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [
			new OutboundChannelDescriptor(
				siteId: $siteId ?? 0,
				channelType: OutboundChannelDescriptor::TYPE_WEBHOOK,
				pluginSlug: 'core',
				externalKey: 'control_plane.runtime_dispatch',
				name: 'Remote Site Runtime Command Dispatch',
				scope: 'global',
				enabled: true,
				providerKey: 'ed25519_http',
				targetSummary: 'Ed25519-signed Control Plane commands pushed to enrolled Remote Site Runtimes.',
			),
		];
	}
}
