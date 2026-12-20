<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class ShippingCarriersAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'carrier_config_saved',
			'carrier_creds_saved',
			'shipping_label_purchased',
			'shipping_label_voided',
			'shipping_tracking_updated',
		];
	}
}
