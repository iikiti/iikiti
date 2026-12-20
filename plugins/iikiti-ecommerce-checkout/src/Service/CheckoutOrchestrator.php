<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Contract\TaxCalculatorInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Coordinates server-side checkout total calculation (subtotal, shipping, priority-ordered tax).
 */
final class CheckoutOrchestrator
{
	/** @var list<TaxCalculatorInterface> */
	private array $taxCalculators = [];

	/**
	 * @param iterable<TaxCalculatorInterface> $taxCalculators
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ecommerce.tax_calculator')]
		iterable $taxCalculators,
	) {
		foreach ($taxCalculators as $calc) {
			$this->taxCalculators[] = $calc;
		}
		usort($this->taxCalculators, static fn (TaxCalculatorInterface $a, TaxCalculatorInterface $b): int => $b->getPriority() <=> $a->getPriority());
	}

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null, vatId?: string|null, discountMinor?: int} $destination
	 *
	 * @return array{subtotal: Money, shipping: Money, discount: Money, tax: Money, grandTotal: Money, reverseCharge: bool, calculationRef: string|null, providerCode: string|null}
	 */
	public function computeTotals(
		PriceableCartInterface $cart,
		array $destination,
		Money $shippingAmount,
		Money $discountAmount,
		bool $taxInclusive,
	): array {
		$subtotal = $cart->getSubtotal();
		$currency = $subtotal->currencyCode;
		$taxDestination = $destination;
		$taxDestination['discountMinor'] = $discountAmount->amountMinor;

		$taxTotal = Money::zero($currency);
		$reverseCharge = false;
		$calculationRef = null;
		$providerCode = null;
		foreach ($this->taxCalculators as $calculator) {
			if ($calculator->supports($cart->getSiteId(), $taxDestination)) {
				$taxResult = $calculator->calculate($cart, $taxDestination, $taxInclusive);
				$taxTotal = $taxResult['totalTax'];
				$reverseCharge = $taxResult['reverseCharge'] ?? false;
				$calculationRef = $taxResult['calculationRef'] ?? null;
				$providerCode = $taxResult['providerCode'] ?? null;
				break;
			}
		}

		$netSubtotal = $subtotal->amountMinor > $discountAmount->amountMinor ?
			Money::ofMinor($subtotal->amountMinor - $discountAmount->amountMinor, $currency) :
			Money::zero($currency);

		$grandTotal = $taxInclusive ?
			$netSubtotal->add($shippingAmount) :
			$netSubtotal->add($shippingAmount)->add($taxTotal);

		return [
			'subtotal' => $subtotal,
			'shipping' => $shippingAmount,
			'discount' => $discountAmount,
			'tax' => $taxTotal,
			'grandTotal' => $grandTotal,
			'reverseCharge' => $reverseCharge,
			'calculationRef' => $calculationRef,
			'providerCode' => $providerCode,
		];
	}
}
