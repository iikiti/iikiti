<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceTaxProviders\EcommerceTaxProvidersBundle;

final readonly class TaxProvidersOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceTaxProvidersBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
