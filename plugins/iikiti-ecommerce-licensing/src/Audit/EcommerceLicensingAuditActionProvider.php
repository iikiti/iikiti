<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class EcommerceLicensingAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_lic_issued',
			'ecom_lic_activated',
			'ecom_lic_deactivated',
			'ecom_lic_suspended',
			'ecom_lic_reactivated',
			'ecom_lic_expired',
			'ecom_lic_revoked',
			'ecom_lic_revealed',
			'ecom_lic_seats_updated',
			'ecom_lic_key_rotated',
			'ecom_lic_policy_saved',
			'ecom_lic_policy_deleted',
		];
	}
}
