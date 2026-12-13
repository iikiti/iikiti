<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceAbandonedCart\EcommerceAbandonedCartBundle;

final readonly class AbandonedCartOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceAbandonedCartBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
