<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class AbandonedCartAuditActionProvider implements AuditActionProviderInterface
{
	/** @return list<string> */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_ac_sequence_saved',
			'ecom_ac_reminder_sent',
			'ecom_ac_recovered',
			'ecom_ac_unsubscribed',
		];
	}
}
