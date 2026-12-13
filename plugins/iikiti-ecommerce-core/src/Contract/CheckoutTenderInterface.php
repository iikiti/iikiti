<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Contract for non-gateway checkout tenders (e.g., gift cards, store credit) that apply atomically
 * inside placeOrder()'s database transaction to offset the remaining amount due.
 */
#[AutoconfigureTag('iikiti.ecommerce.checkout_tender')]
interface CheckoutTenderInterface
{
	public function getCode(): string;

	/**
	 * Higher priority runs earlier in the checkout tender pipeline.
	 */
	public function getPriority(): int;

	public function applyInTransaction(CheckoutTenderContext $context, Money $remainingDue): CheckoutTenderResult;

	public function refundInTransaction(int $siteId, int $orderId, Money $amount, string $idempotencyKey): Money;
}
