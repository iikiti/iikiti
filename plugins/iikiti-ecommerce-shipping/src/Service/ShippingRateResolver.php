<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShipping\Contract\ShippingRateCalculatorInterface;
use iikiti\Extension\EcommerceShipping\Entity\ShippingMethod;
use iikiti\Extension\EcommerceShipping\Entity\ShippingZone;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class ShippingRateResolver
{
	/** @var array<string, ShippingRateCalculatorInterface> */
	private array $calculators = [];

	/**
	 * @param iterable<ShippingRateCalculatorInterface> $calculators
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ShippingZoneResolver $zoneResolver,
		#[AutowireIterator('iikiti.ecommerce.shipping_calculator')]
		iterable $calculators,
	) {
		foreach ($calculators as $calculator) {
			$this->calculators[$calculator->getType()] = $calculator;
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
			$calculator = $this->calculators[$method->getCalculatorType()] ?? null;
			if (null === $calculator) {
				continue;
			}

			$config = $method->getConfigJson();
			$config['cart_subtotal_minor'] = $cartSubtotalMinor;

			$amount = $calculator->calculate($totalWeightGrams, $itemCount, $currencyCode, $config);
			$methodId = $method->getId();
			if (null !== $methodId) {
				$quotes[] = [
					'methodId' => $methodId,
					'code' => $method->getCode(),
					'name' => $method->getName(),
					'amount' => $amount,
				];
			}
		}

		return $quotes;
	}
}
