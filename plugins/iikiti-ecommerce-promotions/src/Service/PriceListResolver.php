<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCore\Contract\PriceResolverInterface;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommercePromotions\Entity\PriceList;
use iikiti\Extension\EcommercePromotions\Entity\PriceListEntry;

/**
 * Resolves customer-type price lists (UserGroup) and bulk quantity/amount tiers.
 */
final class PriceListResolver implements PriceResolverInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly StoreSettingsRepository $settingsRepository,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 100;
	}

	/**
	 * @param list<int> $customerGroupIds
	 */
	#[\Override]
	public function resolveUnitPrice(
		int $siteId,
		int $variantId,
		int $quantity,
		string $currencyCode,
		array $customerGroupIds = [],
	): ?Money {
		return $this->resolveWithBasePrice($siteId, $variantId, $quantity, $currencyCode, null, $customerGroupIds);
	}

	/**
	 * @param list<int> $customerGroupIds
	 * @param list<int> $taxonomyTermIds
	 */
	public function resolveWithBasePrice(
		int $siteId,
		int $variantId,
		int $quantity,
		string $currencyCode,
		?Money $baseUnitPrice,
		array $customerGroupIds = [],
		?int $productId = null,
		array $taxonomyTermIds = [],
		?int $lineSubtotalMinor = null,
	): ?Money {
		$now = new \DateTimeImmutable();
		$currency = strtoupper(trim($currencyCode));

		/** @var list<PriceList> $lists */
		$lists = $this->entityManager->getRepository(PriceList::class)->findBy([
			'siteId' => $siteId,
			'currencyCode' => $currency,
			'enabled' => true,
		]);

		$activeLists = [];
		foreach ($lists as $list) {
			if (!$list->isActiveAt($now)) {
				continue;
			}
			$gid = $list->getUserGroupId();
			if (null !== $gid && !in_array($gid, $customerGroupIds, true)) {
				continue;
			}
			$id = $list->getId();
			if (null !== $id) {
				$activeLists[$id] = $list;
			}
		}

		if ([] === $activeLists) {
			return null;
		}

		/** @var list<PriceListEntry> $entries */
		$entries = $this->entityManager->getRepository(PriceListEntry::class)->findBy([
			'priceListId' => array_keys($activeLists),
		]);

		$settings = $this->settingsRepository->findForSite($siteId);
		$strategy = $settings?->getPriceListResolutionStrategy() ?? StoreSettings::PRICE_LIST_STRATEGY_LOWEST;

		$bestPrice = null;
		$bestPriority = PHP_INT_MIN;

		foreach ($entries as $entry) {
			if (!$this->entryMatches($entry, $variantId, $productId, $taxonomyTermIds, $quantity, $lineSubtotalMinor)) {
				continue;
			}

			$candidate = $this->computeUnitPrice($entry, $currency, $baseUnitPrice);
			if (null === $candidate) {
				continue;
			}

			$priority = $activeLists[$entry->getPriceListId()]->getPriority();
			if (StoreSettings::PRICE_LIST_STRATEGY_HIGHEST_PRIORITY === $strategy) {
				if (null === $bestPrice || $priority > $bestPriority || ($priority === $bestPriority && $candidate->amountMinor < $bestPrice->amountMinor)) {
					$bestPrice = $candidate;
					$bestPriority = $priority;
				}
			} else {
				if (null === $bestPrice || $candidate->amountMinor < $bestPrice->amountMinor) {
					$bestPrice = $candidate;
					$bestPriority = $priority;
				}
			}
		}

		return $bestPrice;
	}

	/**
	 * @param list<int> $taxonomyTermIds
	 */
	private function entryMatches(
		PriceListEntry $entry,
		int $variantId,
		?int $productId,
		array $taxonomyTermIds,
		int $quantity,
		?int $lineSubtotalMinor,
	): bool {
		if ($quantity < $entry->getMinQuantity()) {
			return false;
		}
		if (null !== $entry->getMaxQuantity() && $quantity > $entry->getMaxQuantity()) {
			return false;
		}
		if (null !== $entry->getMinSubtotalMinor() && (null === $lineSubtotalMinor || $lineSubtotalMinor < $entry->getMinSubtotalMinor())) {
			return false;
		}

		return match ($entry->getScopeType()) {
			PriceListEntry::SCOPE_ALL => true,
			PriceListEntry::SCOPE_VARIANT => ($entry->getScopeId() ?? $entry->getVariantId()) === $variantId,
			PriceListEntry::SCOPE_PRODUCT => null !== $productId && $entry->getScopeId() === $productId,
			PriceListEntry::SCOPE_TAXONOMY_TERM => null !== $entry->getScopeId() && in_array($entry->getScopeId(), $taxonomyTermIds, true),
			default => false,
		};
	}

	private function computeUnitPrice(PriceListEntry $entry, string $currency, ?Money $baseUnitPrice): ?Money
	{
		if (PriceListEntry::DISCOUNT_FIXED_UNIT_PRICE === $entry->getDiscountType()) {
			$minor = $entry->getUnitPriceMinor();

			return null !== $minor ? Money::ofMinor(max(0, $minor), $currency) : null;
		}

		if (PriceListEntry::DISCOUNT_PERCENTAGE_OFF === $entry->getDiscountType() && null !== $baseUnitPrice) {
			$bps = $entry->getPercentageBps();
			if (null === $bps) {
				return null;
			}
			// Exact integer-scaled decimal multiplier: (10000 - bps) / 10000
			$keepBps = max(0, 10000 - $bps);
			$factor = sprintf('%d.%04d', intdiv($keepBps, 10000), $keepBps % 10000);

			return $baseUnitPrice->multiply($factor);
		}

		return null;
	}
}
