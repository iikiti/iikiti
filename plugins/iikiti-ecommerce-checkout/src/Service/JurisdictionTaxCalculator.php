<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Contract\TaxCalculatorInterface;
use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Default jurisdiction-based tax calculator supporting both tax-exclusive and tax-inclusive pricing.
 */
final readonly class JurisdictionTaxCalculator implements TaxCalculatorInterface
{
	/**
	 * @param array<string, string> $countryRates ISO-3166 alpha-2 country => decimal rate (e.g. 'US' => '0.0825')
	 */
	public function __construct(
		private array $countryRates = [],
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 0;
	}

	#[\Override]
	public function supports(int $siteId, array $destination): bool
	{
		$country = strtoupper(trim($destination['country']));

		return isset($this->countryRates[$country]);
	}

	#[\Override]
	public function calculate(PriceableCartInterface $cart, array $destination, bool $taxInclusive): array
	{
		$currency = $cart->getCurrencyCode();
		$country = strtoupper(trim($destination['country']));
		$rate = $this->countryRates[$country] ?? '0';
		if ((float) $rate <= 0.0) {
			return ['totalTax' => Money::zero($currency), 'lines' => []];
		}

		$subtotal = $cart->getSubtotal();
		if ($taxInclusive) {
			$factor = rtrim(rtrim(number_format((float) $rate / (1.0 + (float) $rate), 8, '.', ''), '0'), '.');
			$taxAmount = $subtotal->multiply('' === $factor ? '0' : $factor);
		} else {
			$taxAmount = $subtotal->multiply($rate);
		}

		return [
			'totalTax' => $taxAmount,
			'lines' => [
				[
					'label' => sprintf('%s Tax (%s%%)', $country, rtrim(rtrim(number_format((float) $rate * 100.0, 2, '.', ''), '0'), '.')),
					'rate' => $rate,
					'amount' => $taxAmount,
				],
			],
		];
	}
}
