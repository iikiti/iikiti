<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class EcommerceBundlesAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_bundle_saved',
			'ecom_bundle_deleted',
			'ecom_bundle_deducted',
			'ecom_bundle_restocked',
			'ecom_upsell_rule_saved',
			'ecom_upsell_rule_deleted',
			'ecom_upsell_accepted',
			'ecommerce_copurchase_rebuilt',
		];
	}
}
