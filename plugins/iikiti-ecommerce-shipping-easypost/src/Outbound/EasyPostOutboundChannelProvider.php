<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingEasyPost\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceShippingEasyPost\EcommerceShippingEasyPostBundle;

final readonly class EasyPostOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingEasyPostBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
