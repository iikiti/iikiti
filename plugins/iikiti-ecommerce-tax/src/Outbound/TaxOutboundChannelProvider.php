<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceTax\EcommerceTaxBundle;

final readonly class TaxOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceTaxBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
