<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * SPI for plugins that provide downloadable/cacheable tax rate datasets.
 */
#[AutoconfigureTag('iikiti.ecommerce.tax_rate_source')]
interface TaxRateSourceInterface
{
	public function getCode(): string;

	public function getLabel(): string;

	public function checkForUpdates(TaxSourceConfigDto $config): TaxUpdateCheckResult;

	public function downloadRates(TaxSourceConfigDto $config): TaxRateDataset;
}
