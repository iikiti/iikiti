<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxStripe\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceTaxStripe\EcommerceTaxStripeBundle;

final readonly class StripeTaxOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceTaxStripeBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
