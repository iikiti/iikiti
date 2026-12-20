<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShipping\Contract\CarrierApiCalculatorInterface;
use iikiti\Extension\EcommerceShipping\Contract\ShippingRateCalculatorInterface;
use iikiti\Extension\EcommerceShipping\Entity\ShippingMethod;
use iikiti\Extension\EcommerceShipping\Entity\ShippingZone;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class ShippingRateResolver
{
	/** @var array<string, ShippingRateCalculatorInterface> */
	private array $calculators = [];

	/** @var array<string, CarrierApiCalculatorInterface> */
	private array $carrierCalculators = [];

	/**
	 * @param iterable<ShippingRateCalculatorInterface> $calculators
	 * @param iterable<CarrierApiCalculatorInterface>   $carrierCalculators
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ShippingZoneResolver $zoneResolver,
		#[AutowireIterator('iikiti.ecommerce.shipping_calculator')]
		iterable $calculators,
		#[AutowireIterator('iikiti.ecommerce.carrier_calculator')]
		iterable $carrierCalculators = [],
		private readonly ?LoggerInterface $logger = null,
	) {
		foreach ($calculators as $calculator) {
			$this->calculators[$calculator->getType()] = $calculator;
		}
		foreach ($carrierCalculators as $carrierCalculator) {
			$this->carrierCalculators[$carrierCalculator->getCarrierCode()] = $carrierCalculator;
		}
	}

	/**
	 * @param list<int> $customerGroupIds
	 *
	 * @return list<array{methodId: int, code: string, name: string, amount: Money}>
	 */
	public function resolveRates(
		int $siteId,
		string $country,
		?string $state,
		?string $postalCode,
		int $totalWeightGrams,
		int $itemCount,
		int $cartSubtotalMinor,
		string $currencyCode,
		array $customerGroupIds = [],
		?string $city = null,
		?string $line1 = null,
	): array {
		/** @var list<ShippingZone> $zones */
		$zones = $this->entityManager->getRepository(ShippingZone::class)->findBy(['siteId' => $siteId]);
		$zone = $this->zoneResolver->resolve($zones, $country, $state, $postalCode);
		if (null === $zone || null === $zone->getId()) {
			return [];
		}

		/** @var list<ShippingMethod> $methods */
		$methods = $this->entityManager->getRepository(ShippingMethod::class)->findBy([
			'siteId' => $siteId,
			'zoneId' => $zone->getId(),
			'enabled' => true,
		]);

		$quotes = [];
		foreach ($methods as $method) {
			$allowedGroups = $method->getAllowedUserGroupIds();
			if ([] !== $allowedGroups && [] === array_intersect($allowedGroups, $customerGroupIds)) {
				continue;
			}
			$methodId = $method->getId();
			if (null === $methodId) {
				continue;
			}

			$config = $method->getConfigJson();
			$config['cart_subtotal_minor'] = $cartSubtotalMinor;

			if ('carrier_api' === $method->getCalculatorType()) {
				$carrierQuotes = $this->resolveCarrierMethodQuotes(
					$siteId,
					$method,
					$methodId,
					$country,
					$state,
					$postalCode,
					$city,
					$line1,
					$totalWeightGrams,
					$itemCount,
					$currencyCode,
					$config,
				);
				foreach ($carrierQuotes as $carrierQuote) {
					$quotes[] = $carrierQuote;
				}
				continue;
			}

			$calculator = $this->calculators[$method->getCalculatorType()] ?? null;
			if (null === $calculator) {
				continue;
			}

			$amount = $calculator->calculate($totalWeightGrams, $itemCount, $currencyCode, $config);
			$quotes[] = [
				'methodId' => $methodId,
				'code' => $method->getCode(),
				'name' => $method->getName(),
				'amount' => $amount,
			];
		}

		return $quotes;
	}

	/**
	 * @param array<string, mixed> $config
	 *
	 * @return list<array{methodId: int, code: string, name: string, amount: Money}>
	 */
	private function resolveCarrierMethodQuotes(
		int $siteId,
		ShippingMethod $method,
		int $methodId,
		string $country,
		?string $state,
		?string $postalCode,
		?string $city,
		?string $line1,
		int $totalWeightGrams,
		int $itemCount,
		string $currencyCode,
		array $config,
	): array {
		$carrierCode = is_string($config['carrier_code'] ?? null) ? strtolower(trim($config['carrier_code'])) : '';
		if ('' === $carrierCode) {
			return [];
		}
		$carrier = $this->carrierCalculators[$carrierCode] ?? null;
		if (null === $carrier) {
			return [];
		}

		$destination = [
			'country' => $country,
			'state' => $state,
			'postalCode' => $postalCode,
		];
		if (null !== $city && '' !== trim($city)) {
			$destination['city'] = trim($city);
		}
		if (null !== $line1 && '' !== trim($line1)) {
			$destination['line1'] = trim($line1);
		}

		try {
			$services = $carrier->quote($siteId, $destination, $totalWeightGrams, $itemCount, $currencyCode, $config);
		} catch (\Throwable $e) {
			if (method_exists($e, 'isFailClosed') && true === $e->isFailClosed()) {
				throw $e;
			}
			$this->logger?->warning('Live carrier rate lookup failed; falling back to remaining methods.', [
				'site_id' => $siteId,
				'carrier_code' => $carrierCode,
				'method_code' => $method->getCode(),
				'error' => $e->getMessage(),
			]);

			return [];
		}

		$allowedServices = [];
		if (is_array($config['allowed_services'] ?? null)) {
			foreach ($config['allowed_services'] as $svc) {
				if (is_string($svc) && '' !== trim($svc)) {
					$allowedServices[] = strtolower(trim($svc));
				}
			}
		}

		$result = [];
		foreach ($services as $service) {
			$rawServiceCode = trim($service['serviceCode']);
			if ([] !== $allowedServices && !in_array(strtolower($rawServiceCode), $allowedServices, true)) {
				continue;
			}
			$safeServiceCode = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $rawServiceCode);
			if ('' === $safeServiceCode) {
				continue;
			}
			$rawComposite = sprintf('%s:%s', $method->getCode(), $safeServiceCode);
			$compositeCode = strlen($rawComposite) <= 64 ?
				$rawComposite :
				substr($rawComposite, 0, 55).'_'.substr(hash('sha256', $rawComposite), 0, 8);
			$result[] = [
				'methodId' => $methodId,
				'code' => $compositeCode,
				'name' => sprintf('%s — %s', $method->getName(), $service['label']),
				'amount' => $service['amount'],
			];
		}

		return $result;
	}
}
