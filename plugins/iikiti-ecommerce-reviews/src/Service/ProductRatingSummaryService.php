<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceReviews\Entity\ProductRatingSummary;

/**
 * Atomically recomputes denormalized product rating summaries under a PostgreSQL advisory lock.
 */
final class ProductRatingSummaryService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	public function recompute(int $siteId, int $productId): ProductRatingSummary
	{
		/** @var ProductRatingSummary $summary */
		$summary = $this->entityManager->wrapInTransaction(function () use ($siteId, $productId): ProductRatingSummary {
			$conn = $this->entityManager->getConnection();
			$conn->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => sprintf('ecom_rating:%d:%d', $siteId, $productId)],
			);

			$rows = $conn->fetchAllAssociative(
				"SELECT m.rating, m.verified_buyer
				 FROM ecommerce_product_review_meta m
				 INNER JOIN objects c ON c.id = m.comment_id
				 WHERE m.site_id = :siteId
				   AND m.product_id = :productId
				   AND c.comment_status = 'approved'",
				['siteId' => $siteId, 'productId' => $productId],
			);

			$approvedCount = 0;
			$verifiedCount = 0;
			$ratingSum = 0;
			$histogram = ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0];
			foreach ($rows as $row) {
				$rating = (int) ($row['rating'] ?? 0);
				if ($rating < 1 || $rating > 5) {
					continue;
				}
				++$approvedCount;
				$ratingSum += $rating;
				++$histogram[(string) $rating];
				if ((bool) ($row['verified_buyer'] ?? false)) {
					++$verifiedCount;
				}
			}

			/** @var ProductRatingSummary|null $existing */
			$existing = $this->entityManager->find(ProductRatingSummary::class, [
				'siteId' => $siteId,
				'productId' => $productId,
			]);
			if (null === $existing) {
				$existing = new ProductRatingSummary($siteId, $productId);
				$this->entityManager->persist($existing);
			}
			$existing->updateStats($approvedCount, $verifiedCount, $ratingSum, $histogram);
			$this->entityManager->flush();

			return $existing;
		});

		return $summary;
	}

	public function findSummary(int $siteId, int $productId): ?ProductRatingSummary
	{
		/** @var ProductRatingSummary|null $summary */
		$summary = $this->entityManager->find(ProductRatingSummary::class, [
			'siteId' => $siteId,
			'productId' => $productId,
		]);

		return $summary;
	}
}
