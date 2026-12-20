<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxTaxJar\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceTaxTaxJar\EcommerceTaxTaxJarBundle;

final readonly class TaxJarOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceTaxTaxJarBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
