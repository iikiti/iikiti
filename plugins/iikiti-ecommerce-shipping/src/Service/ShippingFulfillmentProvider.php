<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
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
		private readonly ?EntityManagerInterface $entityManager = null,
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
		$city = isset($address['city']) && is_string($address['city']) ? trim($address['city']) : null;
		$line1 = isset($address['line1']) && is_string($address['line1']) ? trim($address['line1']) : null;
		$itemCount = 0;
		foreach ($cart->getPriceableItems() as $item) {
			$itemCount += $item->getQuantity();
		}

		$rates = $this->rateResolver->resolveRates(
			siteId: $siteId,
			country: $country,
			state: $state,
			postalCode: $postalCode,
			totalWeightGrams: $this->resolveTotalWeightGrams($siteId, $cart),
			itemCount: $itemCount,
			cartSubtotalMinor: $cart->getSubtotal()->amountMinor,
			currencyCode: $cart->getCurrencyCode(),
			customerGroupIds: $cart->getCustomerGroupIds(),
			city: $city,
			line1: $line1,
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
		$city = isset($address['city']) && is_string($address['city']) ? trim($address['city']) : null;
		$line1 = isset($address['line1']) && is_string($address['line1']) ? trim($address['line1']) : null;
		$methodCode = isset($selection['shippingMethodCode']) && is_string($selection['shippingMethodCode']) ?
			trim($selection['shippingMethodCode']) :
			'';

		$itemCount = 0;
		foreach ($cart->getPriceableItems() as $item) {
			$itemCount += $item->getQuantity();
		}

		$fee = Money::zero($cart->getCurrencyCode());
		$label = 'Shipping';
		$rates = $this->rateResolver->resolveRates(
			siteId: $siteId,
			country: $country,
			state: $state,
			postalCode: $postalCode,
			totalWeightGrams: $this->resolveTotalWeightGrams($siteId, $cart),
			itemCount: $itemCount,
			cartSubtotalMinor: $cart->getSubtotal()->amountMinor,
			currencyCode: $cart->getCurrencyCode(),
			customerGroupIds: $cart->getCustomerGroupIds(),
			city: $city,
			line1: $line1,
		);
		if ('' !== $methodCode) {
			$matched = false;
			foreach ($rates as $rate) {
				if ($rate['code'] === $methodCode) {
					$fee = $rate['amount'];
					$label = 'Shipping: '.$rate['name'];
					$matched = true;
					break;
				}
			}
			if (!$matched) {
				throw new \DomainException('Selected shipping method is unavailable. Please refresh shipping options.');
			}
		} elseif ([] !== $rates) {
			throw new \DomainException('A shipping method must be selected.');
		}

		$taxDest = ['country' => $country];
		if (null !== $state && '' !== $state) {
			$taxDest['state'] = $state;
		}
		if (null !== $postalCode && '' !== $postalCode) {
			$taxDest['postalCode'] = $postalCode;
		}
		if (null !== $city && '' !== $city) {
			$taxDest['city'] = $city;
		}
		if (null !== $line1 && '' !== $line1) {
			$taxDest['line1'] = $line1;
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

	private function resolveTotalWeightGrams(int $siteId, PriceableCartInterface $cart): int
	{
		if (null === $this->entityManager) {
			return 0;
		}
		$items = $cart->getPriceableItems();
		if ([] === $items) {
			return 0;
		}

		$variantIds = array_values(array_unique(array_filter(
			array_map(static fn ($item): int => $item->getVariantId(), $items),
			static fn (int $id): bool => $id > 0,
		)));
		if ([] === $variantIds) {
			return 0;
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$rows = $conn->fetchAllAssociative(
			sprintf('SELECT id, weight_grams FROM %s.ecommerce_product_variants WHERE id IN (:ids) AND site_id = :siteId', $qSchema),
			['ids' => $variantIds, 'siteId' => $siteId],
			['ids' => ArrayParameterType::INTEGER],
		);

		$weightsById = [];
		foreach ($rows as $row) {
			$weightsById[(int) $row['id']] = isset($row['weight_grams']) ? max(0, (int) $row['weight_grams']) : 0;
		}

		$total = 0;
		foreach ($items as $item) {
			$total += ($weightsById[$item->getVariantId()] ?? 0) * max(0, $item->getQuantity());
		}

		return $total;
	}
}
