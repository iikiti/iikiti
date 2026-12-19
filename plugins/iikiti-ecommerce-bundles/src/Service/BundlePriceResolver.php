<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceCore\Contract\PriceResolverInterface;
use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Resolves static base unit prices for fixed-kit bundles only.
 * Cart-specific mix-and-match bundle discounts and upsell offer token discounts
 * are handled by BundleCartDiscountEvaluator so there is zero double-discounting.
 */
final readonly class BundlePriceResolver implements PriceResolverInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 110;
	}

	#[\Override]
	public function resolveUnitPrice(
		int $siteId,
		int $variantId,
		int $quantity,
		string $currencyCode,
		array $customerGroupIds = [],
	): ?Money {
		/** @var ProductBundle|null $bundle */
		$bundle = $this->entityManager->getRepository(ProductBundle::class)->findOneBy([
			'siteId' => $siteId,
			'variantId' => $variantId,
			'enabled' => true,
		]);
		if (null === $bundle || ProductBundle::TYPE_FIXED_KIT !== $bundle->getBundleType()) {
			return null;
		}

		if (ProductBundle::PRICING_FIXED_PRICE === $bundle->getPricingMode()) {
			$variant = $this->entityManager->find(ProductVariant::class, $variantId);
			if (!$variant instanceof ProductVariant || $variant->getSiteId() !== $siteId) {
				return null;
			}

			return new Money(max(0, $variant->getPrice()->amountMinor), $currencyCode);
		}

		/** @var list<BundleComponent> $components */
		$components = $this->entityManager->getRepository(BundleComponent::class)->findBy([
			'bundleId' => (int) $bundle->getId(),
			'siteId' => $siteId,
		]);
		if ([] === $components) {
			return null;
		}

		$compVariantIds = array_values(array_unique(array_map(
			static fn (BundleComponent $c): int => $c->getComponentVariantId(),
			$components,
		)));
		/** @var list<ProductVariant> $variants */
		$variants = $this->entityManager->getRepository(ProductVariant::class)->findBy([
			'siteId' => $siteId,
			'id' => $compVariantIds,
		]);
		$priceMap = [];
		foreach ($variants as $v) {
			if (null !== $v->getId()) {
				$priceMap[$v->getId()] = $v->getPrice()->amountMinor;
			}
		}

		$componentSum = 0;
		foreach ($components as $comp) {
			$unitMinor = $comp->getPriceOverrideMinor() ?? ($priceMap[$comp->getComponentVariantId()] ?? 0);
			$componentSum += max(0, $unitMinor) * $comp->getQuantity();
		}

		$finalMinor = match ($bundle->getPricingMode()) {
			ProductBundle::PRICING_COMPONENT_SUM_PERCENT_OFF => $componentSum - (int) round(($componentSum * $bundle->getDiscountBps()) / 10000),
			ProductBundle::PRICING_COMPONENT_SUM_FIXED_OFF => $componentSum - $bundle->getDiscountMinor(),
			default => $componentSum,
		};

		return new Money(max(0, $finalMinor), $currencyCode);
	}
}
