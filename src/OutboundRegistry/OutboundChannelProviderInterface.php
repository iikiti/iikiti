<?php

declare(strict_types=1);

namespace iikiti\CMS\OutboundRegistry;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Mandatory registration contract for any plugin that creates email notifications,
 * webhooks, or third-party integrations so administrators, managers, and marketers
 * can audit all outbound channels and where they are assigned.
 */
#[AutoconfigureTag('iikiti.outbound_channel.provider')]
interface OutboundChannelProviderInterface
{
	public function getPluginSlug(): string;

	/** @return list<OutboundChannelDescriptor> */
	public function getRegisteredChannels(?int $siteId = null): array;
}
