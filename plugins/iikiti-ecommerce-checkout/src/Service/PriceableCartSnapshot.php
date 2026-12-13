<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Contract\PriceableLineItemInterface;
use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Immutable snapshot implementing PriceableCartInterface for CheckoutOrchestrator inside placeOrder().
 */
final readonly class PriceableCartSnapshot implements PriceableCartInterface
{
	/**
	 * @param list<int>                        $customerGroupIds
	 * @param list<PriceableLineItemInterface> $items
	 */
	public function __construct(
		private int $siteId,
		private string $currencyCode,
		private ?int $userId,
		private array $customerGroupIds,
		private array $items,
		private Money $subtotal,
		private Money $shippingTotal,
		private ?string $appliedCouponCode,
	) {
	}

	#[\Override]
	public function getSiteId(): int
	{
		return $this->siteId;
	}

	#[\Override]
	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	#[\Override]
	public function getUserId(): ?int
	{
		return $this->userId;
	}

	#[\Override]
	public function getCustomerGroupIds(): array
	{
		return $this->customerGroupIds;
	}

	#[\Override]
	public function getPriceableItems(): array
	{
		return $this->items;
	}

	#[\Override]
	public function getSubtotal(): Money
	{
		return $this->subtotal;
	}

	#[\Override]
	public function getShippingTotal(): Money
	{
		return $this->shippingTotal;
	}

	#[\Override]
	public function getAppliedCouponCode(): ?string
	{
		return $this->appliedCouponCode;
	}
}
