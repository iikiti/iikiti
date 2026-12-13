<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommercePayPal\EcommercePayPalBundle;

final readonly class PayPalOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommercePayPalBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
