<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class B2bAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_b2b_company_saved',
			'ecom_b2b_member_saved',
			'ecom_b2b_member_removed',
			'ecom_b2b_app_submitted',
			'ecom_b2b_app_reviewed',
			'ecom_b2b_approval_created',
			'ecom_b2b_approval_decided',
			'ecom_b2b_rfq_created',
			'ecom_b2b_rfq_quoted',
			'ecom_b2b_rfq_converted',
			'ecom_b2b_invoice_issued',
			'ecom_b2b_invoice_paid',
			'ecom_b2b_invoice_voided',
			'ecom_b2b_invoice_reminded',
			'ecom_b2b_quick_order_used',
		];
	}
}
