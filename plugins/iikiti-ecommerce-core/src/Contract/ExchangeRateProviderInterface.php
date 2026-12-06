<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.exchange_rate_provider')]
interface ExchangeRateProviderInterface
{
	public function getCode(): string;

	/**
	 * Fetch exchange rates relative to $baseCurrency (target_code => decimal rate string).
	 *
	 * @param list<string> $targetCurrencies
	 *
	 * @return array<string, string>
	 */
	public function fetchRates(string $baseCurrency, array $targetCurrencies): array;
}
