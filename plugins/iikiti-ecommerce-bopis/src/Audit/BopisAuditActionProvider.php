<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class BopisAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_bopis_config_saved',
			'ecom_bopis_pickup_preparing',
			'ecom_bopis_pickup_ready',
			'ecom_bopis_pickup_completed',
			'ecom_bopis_pickup_cancelled',
			'ecom_bopis_pickup_expired',
			'ecom_pos_terminal_saved',
			'ecom_pos_terminal_deleted',
			'ecom_pos_session_opened',
			'ecom_pos_session_closed',
			'ecom_pos_order_completed',
		];
	}
}
