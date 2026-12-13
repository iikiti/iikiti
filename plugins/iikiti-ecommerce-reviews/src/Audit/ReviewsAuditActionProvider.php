<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class ReviewsAuditActionProvider implements AuditActionProviderInterface
{
	/** @return list<string> */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_review_submitted',
			'ecom_review_summary_rebuilt',
		];
	}
}
