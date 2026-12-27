<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class LoyaltyAuditActionProvider implements AuditActionProviderInterface
{
	/** @return list<string> */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_loyalty_program_updated',
			'ecom_loyalty_tier_saved',
			'ecom_loyalty_tier_deleted',
			'ecom_loyalty_points_earned',
			'ecom_loyalty_points_redeemed',
			'ecom_loyalty_points_adjusted',
			'ecom_loyalty_points_clawback',
			'ecom_loyalty_points_expired',
			'ecom_loyalty_tier_changed',
		];
	}
}
