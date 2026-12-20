<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierAddress;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierParcel;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierRateRequest;
use iikiti\Extension\EcommerceShippingCarriers\Contract\ShippingCarrierAdapterInterface;
use iikiti\Extension\EcommerceShippingCarriers\EcommerceShippingCarriersBundle;
use iikiti\Extension\EcommerceShippingCarriers\Entity\CarrierConfig;
use iikiti\Extension\EcommerceShippingCarriers\Exception\CarrierRateUnavailableException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Service\ResetInterface;

final class LiveCarrierRateService implements ResetInterface
{
	private const QUOTE_TTL_SECONDS = 60;

	/** @var array<string, array{expiresAt: int, quotes: list<array{serviceCode: string, label: string, amount: Money}>}> */
	private array $quoteCache = [];

	/**
	 * Intentionally does NOT inject CarrierAdapterRegistry so carrier adapters can inject
	 * this service without creating a circular DI dependency.
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly CarrierCredentialResolver $credentialResolver,
		private readonly ?PluginActivationChecker $activationChecker = null,
		private readonly ?ProfilerTimer $profilerTimer = null,
		private readonly ?CacheItemPoolInterface $cache = null,
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->quoteCache = [];
	}

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null} $destination
	 * @param array<string, mixed>                                                                                           $methodConfig
	 *
	 * @return list<array{serviceCode: string, label: string, amount: Money}>
	 */
	public function quoteWithAdapter(
		ShippingCarrierAdapterInterface $adapter,
		int $siteId,
		array $destination,
		int $totalWeightGrams,
		int $itemCount,
		string $currencyCode,
		array $methodConfig = [],
	): array {
		if (null !== $this->profilerTimer) {
			return $this->profilerTimer->measure(
				'iikiti.ecommerce.shipping_carriers.quote',
				fn (): array => $this->doQuote($adapter, $siteId, $destination, $totalWeightGrams, $itemCount, $currencyCode),
				'ecommerce',
			);
		}

		return $this->doQuote($adapter, $siteId, $destination, $totalWeightGrams, $itemCount, $currencyCode);
	}

	/**
	 * @param array{country: string, state?: string|null, postalCode?: string|null, city?: string|null, line1?: string|null} $destination
	 *
	 * @return list<array{serviceCode: string, label: string, amount: Money}>
	 */
	private function doQuote(
		ShippingCarrierAdapterInterface $adapter,
		int $siteId,
		array $destination,
		int $totalWeightGrams,
		int $itemCount,
		string $currencyCode,
	): array {
		$carrierCode = strtolower(trim($adapter->getCarrierCode()));
		$site = $this->credentialResolver->loadSite($siteId);
		if (null === $site) {
			return [];
		}
		if (null !== $this->activationChecker) {
			if (
				!$this->activationChecker->isActiveForSite(EcommerceShippingCarriersBundle::PLUGIN_SLUG, $site) ||
				!$this->activationChecker->isActiveForSite($adapter->getPluginSlug(), $site)
			) {
				return [];
			}
		}

		$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy([
			'siteId' => $siteId,
			'carrierCode' => $carrierCode,
		]);
		if (!$config instanceof CarrierConfig || !$config->isEnabled()) {
			return [];
		}

		$originArr = $config->getOriginAddressJson() ?? [];
		$originCountry = is_string($originArr['country'] ?? null) ? strtoupper(trim($originArr['country'])) : '';
		if ('' === $originCountry) {
			return [];
		}

		$normCurrency = strtoupper(trim($currencyCode));
		$parcelArr = $config->getDefaultParcelJson();
		$effectiveWeight = $totalWeightGrams > 0 ? $totalWeightGrams : max(100, (int) ($parcelArr['weightGrams'] ?? 500));
		$parcel = new CarrierParcel(
			weightGrams: $effectiveWeight,
			lengthMm: max(10, (int) ($parcelArr['lengthMm'] ?? 200)),
			widthMm: max(10, (int) ($parcelArr['widthMm'] ?? 150)),
			heightMm: max(10, (int) ($parcelArr['heightMm'] ?? 100)),
		);

		$cacheKey = 'ecom_carrier_quote_'.hash('sha256', (string) json_encode([
			$siteId,
			$carrierCode,
			$originArr,
			$destination,
			$effectiveWeight,
			$normCurrency,
			$config->getRateMarkupMinor(),
			$config->getRateMarkupBps(),
		]));
		$nowTs = time();
		if (isset($this->quoteCache[$cacheKey]) && $this->quoteCache[$cacheKey]['expiresAt'] > $nowTs) {
			return $this->quoteCache[$cacheKey]['quotes'];
		}
		if (null !== $this->cache) {
			$item = $this->cache->getItem($cacheKey);
			if ($item->isHit()) {
				$cached = $item->get();
				if (is_array($cached)) {
					$hydrated = [];
					foreach ($cached as $row) {
						if (is_array($row) && is_string($row['serviceCode'] ?? null) && is_string($row['label'] ?? null) && isset($row['amountMinor'], $row['currencyCode'])) {
							$hydrated[] = [
								'serviceCode' => $row['serviceCode'],
								'label' => $row['label'],
								'amount' => Money::ofMinor((int) $row['amountMinor'], (string) $row['currencyCode']),
							];
						}
					}
					$this->quoteCache[$cacheKey] = ['expiresAt' => $nowTs + self::QUOTE_TTL_SECONDS, 'quotes' => $hydrated];

					return $hydrated;
				}
			}
		}

		$origin = new CarrierAddress(
			country: $originCountry,
			name: is_string($originArr['name'] ?? null) ? $originArr['name'] : null,
			company: is_string($originArr['company'] ?? null) ? $originArr['company'] : null,
			line1: is_string($originArr['line1'] ?? null) ? $originArr['line1'] : null,
			city: is_string($originArr['city'] ?? null) ? $originArr['city'] : null,
			state: is_string($originArr['state'] ?? null) ? $originArr['state'] : null,
			postalCode: is_string($originArr['postalCode'] ?? null) ? $originArr['postalCode'] : null,
			phone: is_string($originArr['phone'] ?? null) ? $originArr['phone'] : null,
		);
		$dest = new CarrierAddress(
			country: strtoupper(trim($destination['country'])),
			line1: $destination['line1'] ?? null,
			city: $destination['city'] ?? null,
			state: $destination['state'] ?? null,
			postalCode: $destination['postalCode'] ?? null,
		);

		$credentials = $this->credentialResolver->resolve($siteId, $carrierCode, $config->getEnvironment());
		$failClosed = CarrierConfig::FALLBACK_FAIL_CLOSED === $config->getFallbackPolicy();

		try {
			$rawQuotes = $adapter->quoteRates(
				new CarrierRateRequest($siteId, $origin, $dest, $parcel, $normCurrency, max(1, $itemCount)),
				$credentials,
			);
		} catch (\Throwable $e) {
			throw new CarrierRateUnavailableException(sprintf('Carrier "%s" rate lookup failed.', $carrierCode), failClosed: $failClosed, previous: $e);
		}

		$allowedServices = array_map('strtolower', $config->getAllowedServicesJson());
		$markupMinor = $config->getRateMarkupMinor();
		$markupBps = $config->getRateMarkupBps();

		$quotes = [];
		$serializable = [];
		foreach ($rawQuotes as $quote) {
			// Skip mismatched currencies to prevent Money::add() crashes at checkout.
			if ($quote->amount->currencyCode !== $normCurrency) {
				continue;
			}
			if ([] !== $allowedServices && !in_array(strtolower($quote->serviceCode), $allowedServices, true)) {
				continue;
			}
			$amountMinor = $quote->amount->amountMinor;
			if ($markupBps > 0) {
				$amountMinor += intdiv($amountMinor * $markupBps, 10000);
			}
			$amountMinor += $markupMinor;
			$finalMinor = max(0, $amountMinor);

			$quotes[] = [
				'serviceCode' => $quote->serviceCode,
				'label' => $quote->label,
				'amount' => Money::ofMinor($finalMinor, $normCurrency),
			];
			$serializable[] = [
				'serviceCode' => $quote->serviceCode,
				'label' => $quote->label,
				'amountMinor' => $finalMinor,
				'currencyCode' => $normCurrency,
			];
		}

		$this->quoteCache[$cacheKey] = ['expiresAt' => $nowTs + self::QUOTE_TTL_SECONDS, 'quotes' => $quotes];
		if (null !== $this->cache) {
			$item = $this->cache->getItem($cacheKey);
			$item->set($serializable);
			$item->expiresAfter(self::QUOTE_TTL_SECONDS);
			$this->cache->save($item);
		}

		return $quotes;
	}
}
