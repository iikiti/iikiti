<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Service;

use Doctrine\DBAL\Connection;

/**
 * Verifies whether an authenticated customer has a qualifying paid/fulfilled order containing a given product.
 */
final readonly class OrderOwnershipVerifier
{
	public function __construct(
		private Connection $connection,
	) {
	}

	public function findVerifiedOrderId(int $siteId, int $productId, ?int $userId, ?string $email = null): ?int
	{
		// Never grant verified-buyer status based on an unverified guest email string.
		if (null === $userId) {
			return null;
		}

		$sql = "SELECT o.id
			FROM ecommerce_orders o
			INNER JOIN ecommerce_order_items oi ON oi.order_id = o.id
			INNER JOIN ecommerce_product_variants v ON v.id = oi.variant_id
			WHERE o.site_id = :siteId
			  AND v.product_id = :productId
			  AND o.user_id = :userId
			  AND o.state IN ('paid', 'processing', 'partially_shipped', 'shipped', 'completed')
			ORDER BY o.id DESC
			LIMIT 1";

		$orderId = $this->connection->fetchOne($sql, [
			'siteId' => $siteId,
			'productId' => $productId,
			'userId' => $userId,
		]);

		return false !== $orderId && null !== $orderId ? (int) $orderId : null;
	}
}
