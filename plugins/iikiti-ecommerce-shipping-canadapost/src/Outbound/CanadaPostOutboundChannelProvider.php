<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCanadaPost\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceShippingCanadaPost\EcommerceShippingCanadaPostBundle;

final readonly class CanadaPostOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingCanadaPostBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
