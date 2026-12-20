<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Contract\TaxCalculatorInterface;
use iikiti\Extension\EcommerceCore\Exception\TaxCalculationUnavailableException;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceTax\Service\LayeredJurisdictionTaxCalculator;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxLineItem;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxRequest;
use iikiti\Extension\EcommerceTaxProviders\EcommerceTaxProvidersBundle;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxProviderConfig;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * High-priority live tax calculator that evaluates EU/UK VAT reverse charge first,
 * then delegates to the site's active LiveTaxAdapterInterface plugin.
 * Defaults to fail-closed (HTTP 503 via TaxCalculationUnavailableException).
 */
final class LiveTaxCalculator implements TaxCalculatorInterface, ResetInterface
{
	/** @var array<string, array{expiresAt: int, result: array{totalTax: Money, lines: list<array{label: string, rate: string, amount: Money}>, reverseCharge: bool, calculationRef: string|null, providerCode: string|null}}> */
	private array $quoteCache = [];

	private const QUOTE_TTL_SECONDS = 60;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly LiveTaxAdapterRegistry $adapterRegistry,
		private readonly TaxProviderCredentialResolver $credentialResolver,
		private readonly VatValidationService $vatValidationService,
		private readonly ?LayeredJurisdictionTaxCalculator $localFallback = null,
		private readonly ?PluginActivationChecker $activationChecker = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?ProfilerTimer $profilerTimer = null,
		private readonly ?CacheItemPoolInterface $cache = null,
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->quoteCache = [];
	}

	#[\Override]
	public function getPriority(): int
	{
		return 200;
	}

	#[\Override]
	public function supports(int $siteId, array $destination): bool
	{
		if ('' === trim($destination['country'])) {
			return false;
		}
		$site = $this->credentialResolver->loadSite($siteId);
		if (null === $site) {
			return false;
		}
		if (null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(EcommerceTaxProvidersBundle::PLUGIN_SLUG, $site)) {
			return false;
		}

		$config = $this->entityManager->getRepository(TaxProviderConfig::class)->findOneBy(['siteId' => $siteId]);
		if (!$config instanceof TaxProviderConfig) {
			return false;
		}

		if ($config->isVatValidationEnabled() && $config->isVatReverseChargeEnabled() && isset($destination['vatId']) && '' !== trim($destination['vatId'])) {
			return true;
		}

		if (!$config->isEnabled() || 'none' === $config->getProviderCode()) {
			return false;
		}

		return null !== $this->adapterRegistry->get($config->getProviderCode(), $site);
	}

	#[\Override]
	public function calculate(PriceableCartInterface $cart, array $destination, bool $taxInclusive): array
	{
		if (null !== $this->profilerTimer) {
			return $this->profilerTimer->measure(
				'iikiti.ecommerce.tax_providers.calculate',
				fn (): array => $this->doCalculate($cart, $destination, $taxInclusive),
				'ecommerce',
			);
		}

		return $this->doCalculate($cart, $destination, $taxInclusive);
	}

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null, vatId?: string|null, discountMinor?: int} $destination
	 *
	 * @return array{totalTax: Money, lines: list<array{label: string, rate: string, amount: Money}>, reverseCharge: bool, calculationRef: string|null, providerCode: string|null}
	 */
	private function doCalculate(PriceableCartInterface $cart, array $destination, bool $taxInclusive): array
	{
		$siteId = $cart->getSiteId();
		$currency = $cart->getCurrencyCode();
		$discountMinor = max(0, $destination['discountMinor'] ?? 0);
		$config = $this->entityManager->getRepository(TaxProviderConfig::class)->findOneBy(['siteId' => $siteId]);
		if (!$config instanceof TaxProviderConfig) {
			return $this->delegateLocalFallback($cart, $destination, $taxInclusive);
		}

		$vatId = isset($destination['vatId']) ? trim($destination['vatId']) : '';
		if ($config->isVatValidationEnabled() && '' !== $vatId) {
			$vatResult = $this->vatValidationService->validate(
				siteId: $siteId,
				rawVatId: $vatId,
				buyerCountry: $destination['country'],
				sellerCountry: $config->getSellerCountryCode(),
				reverseChargeEnabled: $config->isVatReverseChargeEnabled(),
			);
			if ($vatResult->reverseChargeEligible) {
				return [
					'totalTax' => Money::zero($currency),
					'lines' => [
						[
							'label' => 'EU/UK VAT Reverse Charge (0%)',
							'rate' => '0.0000%',
							'amount' => Money::zero($currency),
						],
					],
					'reverseCharge' => true,
					'calculationRef' => null,
					'providerCode' => 'vat_reverse_charge',
				];
			}
		}

		$site = $this->credentialResolver->loadSite($siteId);
		$adapter = ($config->isEnabled() && null !== $site) ? $this->adapterRegistry->get($config->getProviderCode(), $site) : null;
		if (null === $adapter) {
			return $this->delegateLocalFallback($cart, $destination, $taxInclusive);
		}

		$cacheKey = $this->buildCacheKey($siteId, $adapter->getProviderCode(), $cart, $destination, $discountMinor, $taxInclusive);
		$nowTs = time();
		if (isset($this->quoteCache[$cacheKey]) && $this->quoteCache[$cacheKey]['expiresAt'] > $nowTs) {
			return $this->quoteCache[$cacheKey]['result'];
		}
		if (null !== $this->cache) {
			$item = $this->cache->getItem($cacheKey);
			if ($item->isHit()) {
				$cached = $item->get();
				if (is_array($cached) && isset($cached['totalTaxMinor'], $cached['currencyCode'])) {
					$lines = [];
					foreach ($cached['lines'] ?? [] as $l) {
						if (is_array($l) && isset($l['label'], $l['rate'], $l['amountMinor'])) {
							$lines[] = [
								'label' => (string) $l['label'],
								'rate' => (string) $l['rate'],
								'amount' => Money::ofMinor((int) $l['amountMinor'], (string) $cached['currencyCode']),
							];
						}
					}
					$hydrated = [
						'totalTax' => Money::ofMinor((int) $cached['totalTaxMinor'], (string) $cached['currencyCode']),
						'lines' => $lines,
						'reverseCharge' => (bool) ($cached['reverseCharge'] ?? false),
						'calculationRef' => is_string($cached['calculationRef'] ?? null) ? $cached['calculationRef'] : null,
						'providerCode' => is_string($cached['providerCode'] ?? null) ? $cached['providerCode'] : null,
					];
					$this->quoteCache[$cacheKey] = ['expiresAt' => $nowTs + self::QUOTE_TTL_SECONDS, 'result' => $hydrated];

					return $hydrated;
				}
			}
		}

		$lineItems = [];
		foreach ($cart->getPriceableItems() as $item) {
			$lineItems[] = new LiveTaxLineItem(
				reference: $item->getSku(),
				quantity: $item->getQuantity(),
				amountMinor: $item->getLineTotal()->amountMinor,
				taxClassCode: $item->getTaxClassCode(),
			);
		}

		$request = new LiveTaxRequest(
			siteId: $siteId,
			currencyCode: $currency,
			lineItems: $lineItems,
			shippingMinor: $cart->getShippingTotal()->amountMinor,
			discountMinor: $discountMinor,
			taxInclusive: $taxInclusive,
			destination: $destination,
			originAddress: $config->getOriginAddressJson() ?? [],
			providerOptions: $config->getProviderOptionsJson(),
			customerReference: null !== $cart->getUserId() ? 'user-'.$cart->getUserId() : null,
		);

		$credentials = $this->credentialResolver->resolve($siteId, $adapter->getProviderCode(), $config->getEnvironment());

		try {
			$quote = $adapter->calculate($request, $credentials);
			$result = [
				'totalTax' => $quote->totalTax,
				'lines' => $quote->lines,
				'reverseCharge' => $quote->reverseCharge,
				'calculationRef' => $quote->calculationRef,
				'providerCode' => $adapter->getProviderCode(),
			];
			$this->quoteCache[$cacheKey] = ['expiresAt' => $nowTs + self::QUOTE_TTL_SECONDS, 'result' => $result];
			if (null !== $this->cache) {
				$serialLines = array_map(static fn (array $l): array => [
					'label' => $l['label'],
					'rate' => $l['rate'],
					'amountMinor' => $l['amount']->amountMinor,
				], $quote->lines);
				$item = $this->cache->getItem($cacheKey);
				$item->set([
					'totalTaxMinor' => $quote->totalTax->amountMinor,
					'currencyCode' => $quote->totalTax->currencyCode,
					'lines' => $serialLines,
					'reverseCharge' => $quote->reverseCharge,
					'calculationRef' => $quote->calculationRef,
					'providerCode' => $adapter->getProviderCode(),
				]);
				$item->expiresAfter(self::QUOTE_TTL_SECONDS);
				$this->cache->save($item);
			}

			return $result;
		} catch (\Throwable $e) {
			if (TaxProviderConfig::FALLBACK_LOCAL === $config->getFallbackPolicy() && null !== $this->localFallback) {
				$this->auditRecorder?->record(
					summary: sprintf('Live tax provider %s unavailable; used local tax fallback.', $adapter->getProviderCode()),
					action: 'tax_transaction_failed',
					objectType: 'ecommerce_tax_provider_configs',
					objectId: $config->getId(),
					siteId: $siteId,
				);

				return $this->delegateLocalFallback($cart, $destination, $taxInclusive);
			}

			throw new TaxCalculationUnavailableException(message: sprintf('Tax calculation provider "%s" is temporarily unavailable.', $adapter->getProviderCode()), providerCode: $adapter->getProviderCode(), previous: $e);
		}
	}

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null, vatId?: string|null, discountMinor?: int} $destination
	 *
	 * @return array{totalTax: Money, lines: list<array{label: string, rate: string, amount: Money}>, reverseCharge: bool, calculationRef: string|null, providerCode: string|null}
	 */
	private function delegateLocalFallback(PriceableCartInterface $cart, array $destination, bool $taxInclusive): array
	{
		if (null === $this->localFallback) {
			return [
				'totalTax' => Money::zero($cart->getCurrencyCode()),
				'lines' => [],
				'reverseCharge' => false,
				'calculationRef' => null,
				'providerCode' => null,
			];
		}

		$local = $this->localFallback->calculate($cart, $destination, $taxInclusive);

		return [
			'totalTax' => $local['totalTax'],
			'lines' => $local['lines'],
			'reverseCharge' => false,
			'calculationRef' => null,
			'providerCode' => 'local_fallback',
		];
	}

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null, vatId?: string|null, discountMinor?: int} $destination
	 */
	private function buildCacheKey(int $siteId, string $providerCode, PriceableCartInterface $cart, array $destination, int $discountMinor, bool $taxInclusive): string
	{
		$items = [];
		foreach ($cart->getPriceableItems() as $item) {
			$items[] = [$item->getSku(), $item->getQuantity(), $item->getLineTotal()->amountMinor, $item->getTaxClassCode()];
		}

		return 'ecom_tax_quote_'.hash('sha256', (string) json_encode([
			$siteId,
			$providerCode,
			$cart->getCurrencyCode(),
			$items,
			$cart->getShippingTotal()->amountMinor,
			$discountMinor,
			$destination,
			$taxInclusive,
		]));
	}
}
