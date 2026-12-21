<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCore\Contract\CartDiscountLine;
use iikiti\Extension\EcommerceCore\Contract\ContextAwareCartDiscountEvaluatorInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementContext;
use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommercePromotions\Entity\CouponCode;
use iikiti\Extension\EcommercePromotions\Entity\Promotion;

/**
 * Evaluates applied coupon codes and active automatic promotions via PricingEngine,
 * enforcing AccountType.allowCoupons, CouponEligibilityEvaluator (including account_type),
 * and allow_stack_with_price_lists against the site default.
 */
final readonly class PromotionCartDiscountEvaluator implements ContextAwareCartDiscountEvaluatorInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PricingEngine $pricingEngine,
		private CouponEligibilityEvaluator $couponEvaluator,
		private StoreSettingsRepository $settingsRepository,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 100;
	}

	#[\Override]
	public function evaluateContextualDiscounts(PriceableCartInterface $cart, OrderPlacementContext $context): array
	{
		$settings = $this->settingsRepository->findForSite($context->siteId);
		$siteStackSetting = $settings?->getAllowCouponStackWithPriceLists();
		$now = new \DateTimeImmutable();
		$lines = [];
		$couponPromotionId = null;

		$couponCode = $context->appliedCouponCode;
		if ($context->pricingContext->allowCoupons && null !== $couponCode && '' !== trim($couponCode)) {
			/** @var CouponCode|null $coupon */
			$coupon = $this->entityManager->getRepository(CouponCode::class)->findOneBy([
				'siteId' => $context->siteId,
				'codeNormalized' => CouponCode::normalizeCode($couponCode),
			]);
			if ($coupon instanceof CouponCode) {
				$canStack = !$context->priceListOrAccountDiscountApplied || $coupon->resolveStackWithPriceLists($siteStackSetting);
				$evalCtx = new CouponEvaluationContext(
					siteId: $context->siteId,
					isAuthenticated: $context->isAuthenticated,
					userId: $context->userId,
					userGroupIds: $context->pricingContext->userGroupIds,
					email: $context->customerEmail,
					phone: $context->customerPhone,
					cartSubtotalMinor: $context->subtotalMinor,
					totalItemQuantity: $context->totalItemQuantity,
					productIds: $context->productIds,
					taxonomyTermIds: $context->taxonomyTermIds,
					isFirstOrder: $context->isFirstOrder,
					now: $now,
					accountTypeId: $context->pricingContext->accountTypeId,
				);

				if ($canStack && $this->couponEvaluator->isEligible($coupon, $evalCtx)) {
					/** @var Promotion|null $promo */
					$promo = $this->entityManager->getRepository(Promotion::class)->findOneBy([
						'id' => $coupon->getPromotionId(),
						'siteId' => $context->siteId,
						'enabled' => true,
					]);
					if ($promo instanceof Promotion && $this->isPromotionActiveAt($promo, $now)) {
						$couponPromotionId = $promo->getId();
						$result = $this->pricingEngine->evaluatePromotions($cart, [[
							'name' => $promo->getName(),
							'priority' => $promo->getPriority(),
							'exclusive' => $promo->isExclusive(),
							'rules' => $this->normalizeSpecList($promo->getRulesJson()),
							'actions' => $this->normalizeSpecList($promo->getActionsJson()),
						]]);
						if ($result['totalDiscount']->isPositive()) {
							$lines[] = new CartDiscountLine(
								type: 'coupon',
								label: sprintf('Coupon %s', $coupon->getCodeNormalized()),
								amountMinor: $result['totalDiscount']->amountMinor,
								referenceCode: $coupon->getCodeNormalized(),
							);
						}
					}
				}
			}
		}

		// Evaluate active non-coupon automatic promotions (not gated on allowCoupons).
		/** @var list<Promotion> $activePromotions */
		$activePromotions = $this->entityManager->getRepository(Promotion::class)->findBy([
			'siteId' => $context->siteId,
			'enabled' => true,
		], ['priority' => 'DESC']);
		if ([] !== $activePromotions) {
			$couponPromoIds = [];
			$promoIds = array_values(array_filter(array_map(static fn (Promotion $p): ?int => $p->getId(), $activePromotions), static fn (?int $id): bool => null !== $id));
			if ([] !== $promoIds) {
				/** @var list<CouponCode> $linkedCoupons */
				$linkedCoupons = $this->entityManager->getRepository(CouponCode::class)->findBy([
					'siteId' => $context->siteId,
					'promotionId' => $promoIds,
				]);
				foreach ($linkedCoupons as $linkedCoupon) {
					$couponPromoIds[$linkedCoupon->getPromotionId()] = true;
				}
			}

			$autoSpecs = [];
			foreach ($activePromotions as $promo) {
				$pid = $promo->getId();
				if (null === $pid || $pid === $couponPromotionId || isset($couponPromoIds[$pid])) {
					continue;
				}
				if (!$this->isPromotionActiveAt($promo, $now)) {
					continue;
				}
				$autoSpecs[] = [
					'name' => $promo->getName(),
					'priority' => $promo->getPriority(),
					'exclusive' => $promo->isExclusive(),
					'rules' => $this->normalizeSpecList($promo->getRulesJson()),
					'actions' => $this->normalizeSpecList($promo->getActionsJson()),
				];
			}

			if ([] !== $autoSpecs) {
				$autoResult = $this->pricingEngine->evaluatePromotions($cart, $autoSpecs);
				if ($autoResult['totalDiscount']->isPositive()) {
					$lines[] = new CartDiscountLine(
						type: 'promotion',
						label: 'Automatic promotion discount',
						amountMinor: $autoResult['totalDiscount']->amountMinor,
						referenceCode: null,
					);
				}
			}
		}

		return $lines;
	}

	private function isPromotionActiveAt(Promotion $promo, \DateTimeImmutable $now): bool
	{
		if (null !== $promo->getStartsAt() && $now < $promo->getStartsAt()) {
			return false;
		}
		if (null !== $promo->getEndsAt() && $now > $promo->getEndsAt()) {
			return false;
		}

		return true;
	}

	/**
	 * @param list<array<string, mixed>> $specs
	 *
	 * @return list<array{type: string, config: array<string, mixed>}>
	 */
	private function normalizeSpecList(array $specs): array
	{
		$normalized = [];
		foreach ($specs as $spec) {
			$type = $spec['type'] ?? null;
			$config = $spec['config'] ?? [];
			if (is_string($type) && '' !== $type && is_array($config)) {
				/** @var array<string, mixed> $config */
				$normalized[] = ['type' => $type, 'config' => $config];
			}
		}

		return $normalized;
	}
}
