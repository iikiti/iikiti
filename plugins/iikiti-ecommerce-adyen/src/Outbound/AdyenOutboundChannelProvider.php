<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAdyen\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceAdyen\EcommerceAdyenBundle;

final readonly class AdyenOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceAdyenBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
