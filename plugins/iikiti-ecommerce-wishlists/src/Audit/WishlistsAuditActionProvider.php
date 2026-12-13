<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class WishlistsAuditActionProvider implements AuditActionProviderInterface
{
	/** @return list<string> */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_bis_subscribed',
			'ecom_bis_alerts_sent',
			'ecom_bis_unsubscribed',
		];
	}
}
