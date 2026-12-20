<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxAvalara\Outbound;

use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\EcommerceTaxAvalara\EcommerceTaxAvalaraBundle;

final readonly class AvalaraOutboundChannelProvider implements OutboundChannelProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceTaxAvalaraBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [];
	}
}
