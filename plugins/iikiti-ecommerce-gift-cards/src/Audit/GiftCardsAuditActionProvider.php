<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class GiftCardsAuditActionProvider implements AuditActionProviderInterface
{
	/** @return list<string> */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_gc_issued',
			'ecom_gc_redeemed',
			'ecom_gc_disabled',
			'ecom_sc_adjusted',
			'ecom_sc_redeemed',
			'ecom_sc_refunded',
		];
	}
}
