<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.carrier_calculator')]
interface CarrierApiCalculatorInterface
{
	public function getCarrierCode(): string;

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null} $destination
	 * @param array<string, mixed>                                                  $configuration
	 *
	 * @return list<array{serviceCode: string, label: string, amount: Money}>
	 */
	public function quote(int $siteId, array $destination, int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): array;
}
