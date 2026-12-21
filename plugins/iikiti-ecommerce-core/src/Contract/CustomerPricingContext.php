<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

/**
 * Immutable effective customer pricing context (group memberships, AccountType for
 * B2C or B2B, and optional B2B company inheritance) shared across catalog, cart,
 * promotions, and checkout without creating circular plugin dependencies.
 */
final readonly class CustomerPricingContext
{
	/**
	 * @param list<int> $userGroupIds
	 */
	public function __construct(
		public int $siteId,
		public ?int $userId = null,
		public bool $isAuthenticated = false,
		public array $userGroupIds = [],
		public ?int $accountTypeId = null,
		public ?string $accountTypeCode = null,
		public ?string $accountSegment = null,
		public ?string $accountBadgeLabel = null,
		public ?int $companyId = null,
		public int $defaultDiscountBps = 0,
		public string $discountStackingMode = 'fallback_only',
		public bool $allowCoupons = true,
	) {
	}

	public static function anonymous(int $siteId): self
	{
		return new self(siteId: $siteId, isAuthenticated: false);
	}

	/**
	 * @param list<int> $userGroupIds
	 */
	public function withUserGroupIds(array $userGroupIds): self
	{
		$merged = array_values(array_unique(array_map('intval', $userGroupIds)));
		sort($merged);

		return new self(
			siteId: $this->siteId,
			userId: $this->userId,
			isAuthenticated: $this->isAuthenticated,
			userGroupIds: $merged,
			accountTypeId: $this->accountTypeId,
			accountTypeCode: $this->accountTypeCode,
			accountSegment: $this->accountSegment,
			accountBadgeLabel: $this->accountBadgeLabel,
			companyId: $this->companyId,
			defaultDiscountBps: $this->defaultDiscountBps,
			discountStackingMode: $this->discountStackingMode,
			allowCoupons: $this->allowCoupons,
		);
	}
}
