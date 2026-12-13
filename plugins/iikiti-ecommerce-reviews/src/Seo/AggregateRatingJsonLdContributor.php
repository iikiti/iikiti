<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Seo;

use iikiti\Extension\EcommerceCore\Contract\ProductJsonLdContributorInterface;
use iikiti\Extension\EcommerceReviews\Service\ProductRatingSummaryService;

final readonly class AggregateRatingJsonLdContributor implements ProductJsonLdContributorInterface
{
	public function __construct(
		private ProductRatingSummaryService $summaryService,
	) {
	}

	#[\Override]
	public function contribute(int $siteId, int $productId, array $schema): array
	{
		$summary = $this->summaryService->findSummary($siteId, $productId);
		if (null === $summary || $summary->getApprovedCount() <= 0) {
			return $schema;
		}

		$schema['aggregateRating'] = [
			'@type' => 'AggregateRating',
			'ratingValue' => $summary->getAverageRating(),
			'reviewCount' => $summary->getApprovedCount(),
			'bestRating' => '5',
			'worstRating' => '1',
		];

		return $schema;
	}
}
