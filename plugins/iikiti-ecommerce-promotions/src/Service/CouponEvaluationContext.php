<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

/**
 * Plain evaluation-context DTO so promotions never imports checkout entities (preserving acyclic DAG).
 */
final readonly class CouponEvaluationContext
{
	/**
	 * @param list<int> $userGroupIds
	 * @param list<int> $productIds
	 * @param list<int> $taxonomyTermIds
	 */
	public function __construct(
		public int $siteId,
		public bool $isAuthenticated,
		public ?int $userId,
		public array $userGroupIds,
		public ?string $email,
		public ?string $phone,
		public int $cartSubtotalMinor,
		public int $totalItemQuantity,
		public array $productIds = [],
		public array $taxonomyTermIds = [],
		public ?bool $isFirstOrder = null,
		public int $customerRedemptionCount = 0,
		public ?\DateTimeImmutable $now = null,
		public ?int $accountTypeId = null,
	) {
	}
}
