<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\Extension\EcommerceBundles\Entity\MerchandisingRule;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceBundles\Entity\UpsellOfferToken;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceInventory\Service\InventoryAdjustmentService;

/**
 * Evaluates enabled, in-schedule MerchandisingRules for a storefront placement
 * (cart, checkout, post_purchase), filters out in-cart/OOS items, and mints
 * short-lived (15m TTL) HMAC-SHA256 UpsellOfferTokens for discounted offers.
 */
final readonly class MerchandisingRuleEvaluator
{
	private const TOKEN_TTL_SECONDS = 900;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private InventoryAdjustmentService $adjustmentService,
		private BundleInventoryService $bundleInventoryService,
		private SecretsKeyring $secretsKeyring,
	) {
	}

	/**
	 * @param list<int> $contextVariantIds
	 * @param list<int> $contextProductIds
	 * @param list<int> $customerGroupIds
	 *
	 * @return list<array<string, mixed>>
	 */
	public function evaluate(
		int $siteId,
		string $placement,
		array $contextVariantIds,
		array $contextProductIds,
		int $subtotalMinor,
		array $customerGroupIds = [],
		?int $cartId = null,
		?int $sourceOrderId = null,
		bool $mintTokens = true,
	): array {
		$now = new \DateTimeImmutable();

		/** @var list<MerchandisingRule> $rules */
		$rules = $this->entityManager->getRepository(MerchandisingRule::class)->findBy(
			[
				'siteId' => $siteId,
				'placement' => $placement,
				'enabled' => true,
			],
			['priority' => 'DESC', 'id' => 'ASC'],
		);

		$recommendations = [];
		$seenVariantIds = [];
		$inCartMap = array_fill_keys($contextVariantIds, true);
		$mintedAny = false;

		foreach ($rules as $rule) {
			if (!$rule->isActiveAt($now)) {
				continue;
			}
			if (!$this->matchesConditions($rule->getConditions(), $contextVariantIds, $contextProductIds, $subtotalMinor, $customerGroupIds)) {
				continue;
			}

			$excludeInCart = (bool) ($rule->getConditions()['excludeInCart'] ?? true);
			$candidateIds = [];
			foreach ($rule->getTargetVariantIds() as $tid) {
				if (isset($seenVariantIds[$tid])) {
					continue;
				}
				if ($excludeInCart && isset($inCartMap[$tid])) {
					continue;
				}
				$candidateIds[] = $tid;
			}
			if ([] === $candidateIds) {
				continue;
			}

			/** @var list<ProductVariant> $variants */
			$variants = $this->entityManager->getRepository(ProductVariant::class)->findBy([
				'siteId' => $siteId,
				'id' => $candidateIds,
				'enabled' => true,
			]);
			$variantsById = [];
			foreach ($variants as $v) {
				if (null !== $v->getId()) {
					$variantsById[$v->getId()] = $v;
				}
			}

			/** @var list<ProductBundle> $bundles */
			$bundles = $this->entityManager->getRepository(ProductBundle::class)->findBy([
				'siteId' => $siteId,
				'variantId' => $candidateIds,
				'enabled' => true,
			]);
			$bundlesByVariant = [];
			foreach ($bundles as $b) {
				$bundlesByVariant[$b->getVariantId()] = $b;
			}

			$ruleCount = 0;
			foreach ($candidateIds as $tid) {
				if ($ruleCount >= $rule->getMaxRecommendations()) {
					break;
				}
				$variant = $variantsById[$tid] ?? null;
				if (null === $variant) {
					continue;
				}

				$available = isset($bundlesByVariant[$tid]) ?
					$this->bundleInventoryService->getAvailableBundleQuantity($siteId, $bundlesByVariant[$tid]) :
					((!$variant->isTrackInventory() || $variant->isAllowBackorder()) ?
						999999 :
						$this->adjustmentService->getSiteAvailable($siteId, $tid));

				if ($available <= 0) {
					continue;
				}

				$unitPriceMinor = $variant->getPrice()->amountMinor;
				$discountBps = $rule->getDiscountBps();
				$discountedPriceMinor = $discountBps > 0 ?
					max(0, $unitPriceMinor - (int) round(($unitPriceMinor * $discountBps) / 10000)) :
					$unitPriceMinor;

				$rawToken = null;
				if ($mintTokens && null !== $rule->getId()) {
					[$rawToken, $created] = $this->mintOfferToken(
						siteId: $siteId,
						ruleId: $rule->getId(),
						placement: $placement,
						targetVariantId: $tid,
						discountBps: $discountBps,
						sourceOrderId: $sourceOrderId,
					);
					if ($created) {
						$mintedAny = true;
					}
				}

				$recommendations[] = [
					'ruleId' => $rule->getId(),
					'ruleName' => $rule->getName(),
					'offerType' => $rule->getOfferType(),
					'placement' => $placement,
					'headline' => $rule->getHeadline(),
					'ctaLabel' => $rule->getCtaLabel(),
					'variantId' => $tid,
					'productId' => $variant->getProductId(),
					'sku' => $variant->getSku(),
					'title' => $variant->getTitle(),
					'currencyCode' => $variant->getPrice()->currencyCode,
					'unitPriceMinor' => $unitPriceMinor,
					'discountBps' => $discountBps,
					'discountedPriceMinor' => $discountedPriceMinor,
					'offerToken' => $rawToken,
				];
				$seenVariantIds[$tid] = true;
				++$ruleCount;
			}
		}

		if ($mintedAny) {
			$this->entityManager->flush();
		}

		return $recommendations;
	}

	public function hashOfferToken(int $siteId, #[\SensitiveParameter] string $rawToken): string
	{
		$masterKey = $this->secretsKeyring->getActiveKey();
		$subkey = hash_hkdf('sha256', $masterKey, 32, 'iikiti-ecommerce-bundles:upsell-token:'.$siteId);

		return hash_hmac('sha256', trim($rawToken), $subkey);
	}

	public function findValidOfferToken(int $siteId, #[\SensitiveParameter] string $rawToken): ?UpsellOfferToken
	{
		$trimmed = trim($rawToken);
		if ('' === $trimmed) {
			return null;
		}

		$now = new \DateTimeImmutable();
		foreach ($this->secretsKeyring->getKeyIds() as $keyId) {
			$subkey = hash_hkdf('sha256', $this->secretsKeyring->getKey($keyId), 32, 'iikiti-ecommerce-bundles:upsell-token:'.$siteId);
			$hash = hash_hmac('sha256', $trimmed, $subkey);

			/** @var UpsellOfferToken|null $token */
			$token = $this->entityManager->getRepository(UpsellOfferToken::class)->findOneBy([
				'siteId' => $siteId,
				'tokenHash' => $hash,
			]);
			if (null !== $token && null === $token->getAcceptedAt() && !$token->isExpired($now)) {
				return $token;
			}
		}

		return null;
	}

	/**
	 * Mints (or reuses an unexpired, unaccepted, unbound) offer token without pre-binding cartId.
	 *
	 * @return array{0: string, 1: bool} [rawToken, createdNewRow]
	 */
	private function mintOfferToken(
		int $siteId,
		int $ruleId,
		string $placement,
		int $targetVariantId,
		int $discountBps,
		?int $sourceOrderId,
	): array {
		$now = new \DateTimeImmutable();

		// Reuse an existing unexpired, unaccepted, unbound token row to avoid DB write bloat on GET.
		$qb = $this->entityManager->createQueryBuilder()->
			select('t')->
			from(UpsellOfferToken::class, 't')->
			where('t.siteId = :siteId')->
			andWhere('t.ruleId = :ruleId')->
			andWhere('t.placement = :placement')->
			andWhere('t.targetVariantId = :targetVariantId')->
			andWhere('t.discountBps = :discountBps')->
			andWhere('t.acceptedAt IS NULL')->
			andWhere('t.cartId IS NULL')->
			andWhere('t.expiresAt > :now')->
			setParameter('siteId', $siteId)->
			setParameter('ruleId', $ruleId)->
			setParameter('placement', $placement)->
			setParameter('targetVariantId', $targetVariantId)->
			setParameter('discountBps', $discountBps)->
			setParameter('now', $now)->
			orderBy('t.expiresAt', 'DESC')->
			setMaxResults(1);

		if (null === $sourceOrderId) {
			$qb->andWhere('t.sourceOrderId IS NULL');
		} else {
			$qb->andWhere('t.sourceOrderId = :sourceOrderId')->
				setParameter('sourceOrderId', $sourceOrderId);
		}

		/** @var UpsellOfferToken|null $existing */
		$existing = $qb->getQuery()->getOneOrNullResult();
		if (null !== $existing) {
			$candidateRaw = $this->deriveDeterministicRawToken(
				siteId: $siteId,
				ruleId: $ruleId,
				placement: $placement,
				targetVariantId: $targetVariantId,
				sourceOrderId: $sourceOrderId,
				expiresAtTs: $existing->getExpiresAt()->getTimestamp(),
			);
			if (hash_equals($existing->getTokenHash(), $this->hashOfferToken($siteId, $candidateRaw))) {
				return [$candidateRaw, false];
			}
		}

		$expiresAt = $now->modify(sprintf('+%d seconds', self::TOKEN_TTL_SECONDS));
		$rawToken = $this->deriveDeterministicRawToken(
			siteId: $siteId,
			ruleId: $ruleId,
			placement: $placement,
			targetVariantId: $targetVariantId,
			sourceOrderId: $sourceOrderId,
			expiresAtTs: $expiresAt->getTimestamp(),
		);
		$hash = $this->hashOfferToken($siteId, $rawToken);

		$this->entityManager->persist(new UpsellOfferToken(
			siteId: $siteId,
			ruleId: $ruleId,
			placement: $placement,
			targetVariantId: $targetVariantId,
			discountBps: $discountBps,
			tokenHash: $hash,
			expiresAt: $expiresAt,
			sourceOrderId: $sourceOrderId,
			cartId: null,
		));

		return [$rawToken, true];
	}

	private function deriveDeterministicRawToken(
		int $siteId,
		int $ruleId,
		string $placement,
		int $targetVariantId,
		?int $sourceOrderId,
		int $expiresAtTs,
	): string {
		$masterKey = $this->secretsKeyring->getActiveKey();
		$subkey = hash_hkdf('sha256', $masterKey, 32, 'iikiti-ecommerce-bundles:upsell-raw-token:'.$siteId);
		$payload = sprintf('%d|%d|%s|%d|%s|%d', $siteId, $ruleId, $placement, $targetVariantId, null === $sourceOrderId ? 'none' : (string) $sourceOrderId, $expiresAtTs);

		return rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $subkey, true)), '+/', '-_'), '=');
	}

	/**
	 * @param array<string, mixed> $conditions
	 * @param list<int>            $contextVariantIds
	 * @param list<int>            $contextProductIds
	 * @param list<int>            $customerGroupIds
	 */
	private function matchesConditions(
		array $conditions,
		array $contextVariantIds,
		array $contextProductIds,
		int $subtotalMinor,
		array $customerGroupIds,
	): bool {
		if (isset($conditions['minSubtotalMinor']) && $subtotalMinor < (int) $conditions['minSubtotalMinor']) {
			return false;
		}
		if (isset($conditions['maxSubtotalMinor']) && $subtotalMinor > (int) $conditions['maxSubtotalMinor']) {
			return false;
		}

		$triggerVariants = array_values(array_filter(array_map('intval', is_array($conditions['triggerVariantIds'] ?? null) ? $conditions['triggerVariantIds'] : []), static fn (int $v): bool => $v > 0));
		if ([] !== $triggerVariants && [] === array_intersect($triggerVariants, $contextVariantIds)) {
			return false;
		}

		$triggerProducts = array_values(array_filter(array_map('intval', is_array($conditions['triggerProductIds'] ?? null) ? $conditions['triggerProductIds'] : []), static fn (int $v): bool => $v > 0));
		if ([] !== $triggerProducts && [] === array_intersect($triggerProducts, $contextProductIds)) {
			return false;
		}

		$groupIds = array_values(array_filter(array_map('intval', is_array($conditions['customerGroupIds'] ?? null) ? $conditions['customerGroupIds'] : []), static fn (int $v): bool => $v > 0));
		if ([] !== $groupIds && [] === array_intersect($groupIds, $customerGroupIds)) {
			return false;
		}

		return true;
	}
}
