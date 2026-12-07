<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Source;

use iikiti\Extension\EcommerceCore\Contract\TaxRateDataset;
use iikiti\Extension\EcommerceCore\Contract\TaxRateSourceInterface;
use iikiti\Extension\EcommerceCore\Contract\TaxSourceConfigDto;
use iikiti\Extension\EcommerceCore\Contract\TaxUpdateCheckResult;

final class ManualTaxRateSource implements TaxRateSourceInterface
{
	#[\Override]
	public function getCode(): string
	{
		return 'manual';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Manual Admin Tax Rates';
	}

	#[\Override]
	public function checkForUpdates(TaxSourceConfigDto $config): TaxUpdateCheckResult
	{
		return new TaxUpdateCheckResult(hasUpdate: false, message: 'Manual tax rates are managed directly in the Admin UI.');
	}

	#[\Override]
	public function downloadRates(TaxSourceConfigDto $config): TaxRateDataset
	{
		return new TaxRateDataset(version: 'manual', records: []);
	}
}
