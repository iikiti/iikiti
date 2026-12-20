<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Contract;

use iikiti\Extension\EcommerceTaxProviders\Entity\TaxProviderConfig;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * SPI implemented by first-party and third-party live tax provider plugins
 * (e.g., Stripe Tax, Avalara AvaTax, TaxJar).
 */
#[AutoconfigureTag('iikiti.ecommerce.live_tax_adapter')]
interface LiveTaxAdapterInterface
{
	/**
	 * Plugin slug checked via PluginActivationChecker::isActiveForSite().
	 */
	public function getPluginSlug(): string;

	public function getProviderCode(): string;

	public function getDisplayName(): string;

	public function calculate(LiveTaxRequest $request, TaxProviderCredentials $credentials): LiveTaxQuote;

	public function commit(LiveTaxCommitRequest $request, TaxProviderCredentials $credentials): LiveTaxTransactionResult;

	public function voidOrRefund(LiveTaxVoidRequest $request, TaxProviderCredentials $credentials): bool;

	/**
	 * @return array{ok: bool, message: string}
	 */
	public function testConnection(TaxProviderConfig $config, TaxProviderCredentials $credentials): array;
}
