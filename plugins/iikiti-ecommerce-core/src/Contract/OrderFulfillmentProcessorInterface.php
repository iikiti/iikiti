<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Computes authoritative fulfillment fee/tax destination and records fulfillment state in-transaction.
 */
#[AutoconfigureTag('iikiti.ecommerce.fulfillment_processor')]
interface OrderFulfillmentProcessorInterface
{
	public function supportsMode(string $mode): bool;

	/**
	 * @param array<string, mixed> $selection
	 */
	public function resolveQuoteAndTaxDestination(int $siteId, PriceableCartInterface $cart, array $selection): FulfillmentQuoteResult;

	/**
	 * Runs inside the order placement DB transaction (must not perform external network I/O).
	 *
	 * @param array<string, mixed> $selection
	 * @param array<string, mixed> $customerContext
	 */
	public function processInTransaction(
		int $siteId,
		int $orderId,
		string $orderNumber,
		PriceableCartInterface $cart,
		array $selection,
		array $customerContext,
	): void;

	/**
	 * Invoked after the order placement DB transaction commits (safe for emails/notifications).
	 */
	public function postCommit(int $siteId, int $orderId): void;
}
