<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\CartBundleSelection;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceBundles\Entity\UpsellOfferToken;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceCore\Contract\CartDiscountEvaluatorInterface;
use iikiti\Extension\EcommerceCore\Contract\CartDiscountLine;
use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;

/**
 * Evaluates cart-specific mix-and-match bundle savings (from CartBundleSelection)
 * and accepted, unexpired cart/checkout UpsellOfferToken discounts.
 * Fixed-kit base pricing is exclusively handled by BundlePriceResolver (no double-discount).
 */
final readonly class BundleCartDiscountEvaluator implements CartDiscountEvaluatorInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 50;
	}

	/**
	 * @return list<CartDiscountLine>
	 */
	#[\Override]
	public function evaluateCartDiscounts(int $siteId, int $cartId, PriceableCartInterface $cart): array
	{
		$lines = [];

		$lineTotalsByVariant = [];
		$qtyByVariant = [];
		foreach ($cart->getPriceableItems() as $item) {
			$vid = $item->getVariantId();
			$lineTotalsByVariant[$vid] = ($lineTotalsByVariant[$vid] ?? 0) + $item->getLineTotal()->amountMinor;
			$qtyByVariant[$vid] = ($qtyByVariant[$vid] ?? 0) + $item->getQuantity();
		}

		/** @var list<CartBundleSelection> $selections */
		$selections = $this->entityManager->getRepository(CartBundleSelection::class)->findBy([
			'siteId' => $siteId,
			'cartId' => $cartId,
		]);
		if ([] !== $selections) {
			$bundleIds = array_values(array_unique(array_map(
				static fn (CartBundleSelection $s): int => $s->getBundleId(),
				$selections,
			)));
			/** @var list<ProductBundle> $bundles */
			$bundles = $this->entityManager->getRepository(ProductBundle::class)->findBy([
				'siteId' => $siteId,
				'id' => $bundleIds,
			]);
			$bundlesById = [];
			foreach ($bundles as $bundle) {
				if (null !== $bundle->getId()) {
					$bundlesById[$bundle->getId()] = $bundle;
				}
			}

			/** @var list<BundleComponent> $allBundleComponents */
			$allBundleComponents = $this->entityManager->getRepository(BundleComponent::class)->findBy([
				'siteId' => $siteId,
				'bundleId' => $bundleIds,
			]);
			$componentsByBundleAndVariant = [];
			$compVariantIds = [];
			foreach ($allBundleComponents as $comp) {
				$key = sprintf('%d:%d', $comp->getBundleId(), $comp->getComponentVariantId());
				$componentsByBundleAndVariant[$key] = $comp;
				$compVariantIds[] = $comp->getComponentVariantId();
			}
			$compVariantIds = array_values(array_unique($compVariantIds));
			/** @var list<ProductVariant> $compVariants */
			$compVariants = [] !== $compVariantIds ?
				$this->entityManager->getRepository(ProductVariant::class)->findBy([
					'siteId' => $siteId,
					'id' => $compVariantIds,
				]) :
				[];
			$priceMap = [];
			foreach ($compVariants as $cv) {
				if (null !== $cv->getId()) {
					$priceMap[$cv->getId()] = $cv->getPrice()->amountMinor;
				}
			}

			foreach ($selections as $selection) {
				$bundleVariantId = $selection->getBundleVariantId();
				$liveQty = $qtyByVariant[$bundleVariantId] ?? 0;
				$liveLineTotal = $lineTotalsByVariant[$bundleVariantId] ?? 0;
				if ($liveQty <= 0 || $liveLineTotal <= 0) {
					continue;
				}

				$bundle = $bundlesById[$selection->getBundleId()] ?? null;
				$effectiveQty = min($selection->getQuantity(), $liveQty);
				$unitDiscountMinor = $selection->getUnitDiscountMinor();

				if (null !== $bundle) {
					$componentSum = 0;
					foreach ($selection->getSelectedComponents() as $sc) {
						$compKey = sprintf('%d:%d', $selection->getBundleId(), $sc['componentVariantId']);
						$comp = $componentsByBundleAndVariant[$compKey] ?? null;
						$unitMinor = null !== $comp ?
							($comp->getPriceOverrideMinor() ?? ($priceMap[$sc['componentVariantId']] ?? 0)) :
							($priceMap[$sc['componentVariantId']] ?? 0);
						$componentSum += max(0, $unitMinor) * max(1, $sc['quantityPerBundle']);
					}
					$unitDiscountMinor = match ($bundle->getPricingMode()) {
						ProductBundle::PRICING_COMPONENT_SUM_PERCENT_OFF => (int) round(($componentSum * $bundle->getDiscountBps()) / 10000),
						ProductBundle::PRICING_COMPONENT_SUM_FIXED_OFF => min($componentSum, $bundle->getDiscountMinor()),
						default => 0,
					};
				}

				$totalMinor = min(max(0, $unitDiscountMinor) * $effectiveQty, $liveLineTotal);
				if ($totalMinor > 0) {
					$lines[] = new CartDiscountLine(
						type: 'bundle_discount',
						label: sprintf('Bundle savings (Bundle #%d)', $selection->getBundleId()),
						amountMinor: $totalMinor,
						referenceCode: sprintf('bundle:%d', $selection->getBundleId()),
					);
				}
			}
		}

		$now = new \DateTimeImmutable();
		/** @var list<UpsellOfferToken> $tokens */
		$tokens = $this->entityManager->createQueryBuilder()->
			select('t')->
			from(UpsellOfferToken::class, 't')->
			where('t.siteId = :siteId')->
			andWhere('t.cartId = :cartId')->
			andWhere('t.acceptedAt IS NOT NULL')->
			andWhere('t.createdOrderId IS NULL')->
			andWhere('t.expiresAt >= :now')->
			setParameter('siteId', $siteId)->
			setParameter('cartId', $cartId)->
			setParameter('now', $now)->
			getQuery()->
			getResult();

		// Deduplicate to at most 1 upsell discount per targetVariantId (highest discountBps).
		/** @var array<int, UpsellOfferToken> $bestTokenByVariant */
		$bestTokenByVariant = [];
		foreach ($tokens as $token) {
			if ($token->getDiscountBps() <= 0) {
				continue;
			}
			$targetVariantId = $token->getTargetVariantId();
			$existingBest = $bestTokenByVariant[$targetVariantId] ?? null;
			if (null === $existingBest || $token->getDiscountBps() > $existingBest->getDiscountBps()) {
				$bestTokenByVariant[$targetVariantId] = $token;
			}
		}

		foreach ($bestTokenByVariant as $targetVariantId => $token) {
			$eligibleMinor = $lineTotalsByVariant[$targetVariantId] ?? 0;
			if ($eligibleMinor <= 0) {
				continue;
			}
			$discountMinor = (int) round(($eligibleMinor * $token->getDiscountBps()) / 10000);
			if ($discountMinor > 0) {
				$lines[] = new CartDiscountLine(
					type: 'upsell_offer',
					label: sprintf('Special offer discount (%d%% off)', (int) round($token->getDiscountBps() / 100)),
					amountMinor: min($discountMinor, $eligibleMinor),
					referenceCode: sprintf('upsell_rule:%d', $token->getRuleId()),
				);
			}
		}

		return $lines;
	}
}
