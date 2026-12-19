<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\CartBundleSelection;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceCore\Contract\CartLinePriceResolverInterface;
use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Computes the authoritative gross component sum for TYPE_MIX_AND_MATCH cart
 * items from persisted CartBundleSelection rows and live ProductVariant prices.
 * Discounts are applied separately by BundleCartDiscountEvaluator so there is
 * no double-discounting.
 */
final readonly class BundleCartLinePriceResolver implements CartLinePriceResolverInterface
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
	public function resolveCartItemUnitPrice(
		int $siteId,
		int $cartId,
		int $cartItemId,
		int $variantId,
		int $quantity,
		string $currencyCode,
	): ?Money {
		/** @var ProductBundle|null $bundle */
		$bundle = $this->entityManager->getRepository(ProductBundle::class)->findOneBy([
			'siteId' => $siteId,
			'variantId' => $variantId,
			'enabled' => true,
		]);
		if (null === $bundle || null === $bundle->getId() || ProductBundle::TYPE_MIX_AND_MATCH !== $bundle->getBundleType()) {
			return null;
		}

		/** @var CartBundleSelection|null $selection */
		$selection = $this->entityManager->getRepository(CartBundleSelection::class)->findOneBy([
			'siteId' => $siteId,
			'cartId' => $cartId,
			'bundleVariantId' => $variantId,
		]);
		if (null === $selection || [] === $selection->getSelectedComponents()) {
			return null;
		}

		$bundleId = $bundle->getId();
		/** @var list<BundleComponent> $components */
		$components = $this->entityManager->getRepository(BundleComponent::class)->findBy([
			'siteId' => $siteId,
			'bundleId' => $bundleId,
		]);
		$bySlotAndVariant = [];
		$byVariant = [];
		$compVariantIds = [];
		foreach ($components as $comp) {
			if (null !== $comp->getSlotId()) {
				$bySlotAndVariant[sprintf('%d:%d', $comp->getSlotId(), $comp->getComponentVariantId())] = $comp;
			}
			$byVariant[$comp->getComponentVariantId()] = $comp;
			$compVariantIds[] = $comp->getComponentVariantId();
		}

		$compVariantIds = array_values(array_unique($compVariantIds));
		/** @var list<ProductVariant> $variants */
		$variants = [] !== $compVariantIds ?
			$this->entityManager->getRepository(ProductVariant::class)->findBy([
				'siteId' => $siteId,
				'id' => $compVariantIds,
			]) :
			[];
		$priceMap = [];
		foreach ($variants as $v) {
			if (null !== $v->getId()) {
				$priceMap[$v->getId()] = $v->getPrice()->amountMinor;
			}
		}

		$componentSum = 0;
		foreach ($selection->getSelectedComponents() as $sc) {
			$cvid = $sc['componentVariantId'];
			$slotId = $sc['slotId'];
			$comp = null !== $slotId ?
				($bySlotAndVariant[sprintf('%d:%d', $slotId, $cvid)] ?? $byVariant[$cvid] ?? null) :
				($byVariant[$cvid] ?? null);
			$unitMinor = null !== $comp ?
				($comp->getPriceOverrideMinor() ?? ($priceMap[$cvid] ?? 0)) :
				($priceMap[$cvid] ?? 0);
			$componentSum += max(0, $unitMinor) * max(1, $sc['quantityPerBundle']);
		}

		return Money::ofMinor(max(0, $componentSum), $currencyCode);
	}
}
