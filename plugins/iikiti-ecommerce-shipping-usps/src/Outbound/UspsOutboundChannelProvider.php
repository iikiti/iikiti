<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingUsps\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceShippingUsps\EcommerceShippingUspsBundle;

final readonly class UspsOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingUspsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
