<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Service;

use iikiti\Extension\EcommerceCore\Contract\FulfillmentOptionProviderInterface;
use iikiti\Extension\EcommerceCore\Contract\FulfillmentQuoteResult;
use iikiti\Extension\EcommerceCore\Contract\OrderFulfillmentProcessorInterface;
use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Exposes ShippingRateResolver to checkout via the core Fulfillment SPI contracts.
 */
final class ShippingFulfillmentProvider implements FulfillmentOptionProviderInterface, OrderFulfillmentProcessorInterface
{
	public function __construct(
		private readonly ShippingRateResolver $rateResolver,
	) {
	}

	#[\Override]
	public function getMode(): string
	{
		return 'shipping';
	}

	#[\Override]
	public function supportsMode(string $mode): bool
	{
		return 'shipping' === $mode;
	}

	#[\Override]
	public function getOptions(int $siteId, PriceableCartInterface $cart, array $context): array
	{
		$address = is_array($context['shippingAddress'] ?? null) ? $context['shippingAddress'] : [];
		$country = isset($address['country']) && is_string($address['country']) ? strtoupper(trim($address['country'])) : '';
		if ('' === $country) {
			return ['available' => true, 'methods' => []];
		}

		$state = isset($address['state']) && is_string($address['state']) ? trim($address['state']) : null;
		$postalCode = isset($address['postalCode']) && is_string($address['postalCode']) ? trim($address['postalCode']) : null;
		$itemCount = 0;
		foreach ($cart->getPriceableItems() as $item) {
			$itemCount += $item->getQuantity();
		}

		$rates = $this->rateResolver->resolveRates(
			siteId: $siteId,
			country: $country,
			state: $state,
			postalCode: $postalCode,
			totalWeightGrams: 0,
			itemCount: $itemCount,
			cartSubtotalMinor: $cart->getSubtotal()->amountMinor,
			currencyCode: $cart->getCurrencyCode(),
			customerGroupIds: $cart->getCustomerGroupIds(),
		);

		return [
			'available' => true,
			'methods' => array_map(static fn (array $r): array => [
				'methodId' => $r['methodId'],
				'code' => $r['code'],
				'name' => $r['name'],
				'amountMinor' => $r['amount']->amountMinor,
				'currencyCode' => $r['amount']->currencyCode,
			], $rates),
		];
	}

	#[\Override]
	public function resolveQuoteAndTaxDestination(int $siteId, PriceableCartInterface $cart, array $selection): FulfillmentQuoteResult
	{
		$address = is_array($selection['shippingAddress'] ?? null) ? $selection['shippingAddress'] : [];
		$country = isset($address['country']) && is_string($address['country']) ? strtoupper(trim($address['country'])) : '';
		if ('' === $country) {
			return new FulfillmentQuoteResult(
				fulfillmentFee: Money::zero($cart->getCurrencyCode()),
				taxDestination: ['country' => ''],
				label: 'Shipping',
			);
		}

		$state = isset($address['state']) && is_string($address['state']) ? trim($address['state']) : null;
		$postalCode = isset($address['postalCode']) && is_string($address['postalCode']) ? trim($address['postalCode']) : null;
		$methodCode = isset($selection['shippingMethodCode']) && is_string($selection['shippingMethodCode']) ?
			trim($selection['shippingMethodCode']) :
			'';

		$itemCount = 0;
		foreach ($cart->getPriceableItems() as $item) {
			$itemCount += $item->getQuantity();
		}

		$fee = Money::zero($cart->getCurrencyCode());
		$label = 'Shipping';
		if ('' !== $methodCode) {
			$rates = $this->rateResolver->resolveRates(
				siteId: $siteId,
				country: $country,
				state: $state,
				postalCode: $postalCode,
				totalWeightGrams: 0,
				itemCount: $itemCount,
				cartSubtotalMinor: $cart->getSubtotal()->amountMinor,
				currencyCode: $cart->getCurrencyCode(),
				customerGroupIds: $cart->getCustomerGroupIds(),
			);
			foreach ($rates as $rate) {
				if ($rate['code'] === $methodCode) {
					$fee = $rate['amount'];
					$label = 'Shipping: '.$rate['name'];
					break;
				}
			}
		}

		$taxDest = ['country' => $country];
		if (null !== $state && '' !== $state) {
			$taxDest['state'] = $state;
		}
		if (null !== $postalCode && '' !== $postalCode) {
			$taxDest['postalCode'] = $postalCode;
		}

		return new FulfillmentQuoteResult(
			fulfillmentFee: $fee,
			taxDestination: $taxDest,
			label: $label,
			metadata: ['shippingMethodCode' => '' !== $methodCode ? $methodCode : null],
		);
	}

	#[\Override]
	public function processInTransaction(
		int $siteId,
		int $orderId,
		string $orderNumber,
		PriceableCartInterface $cart,
		array $selection,
		array $customerContext,
	): void {
		// Shipping Shipment records are created asynchronously during warehouse allocation/fulfillment.
	}

	#[\Override]
	public function postCommit(int $siteId, int $orderId): void
	{
		// No post-commit notifications required for shipping checkout.
	}
}
