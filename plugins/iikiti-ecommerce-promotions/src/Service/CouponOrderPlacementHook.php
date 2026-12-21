<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceCore\Contract\ContextAwareOrderPlacementHookInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementContext;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommercePromotions\Entity\CouponCode;

/**
 * Atomically validates and redeems the applied coupon inside OrderCreationService's
 * DB transaction and emits the existing `ecom_coupon_redeemed` audit entry post-commit.
 */
final readonly class CouponOrderPlacementHook implements ContextAwareOrderPlacementHookInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private CouponRedemptionService $redemptionService,
		private StoreSettingsRepository $settingsRepository,
		private AuditRecorder $auditRecorder,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 100;
	}

	#[\Override]
	public function inOrderTransaction(OrderPlacementContext $context): array
	{
		$code = $context->appliedCouponCode;
		if (null === $code || '' === trim($code)) {
			return [];
		}
		if (!$context->pricingContext->allowCoupons) {
			throw new \DomainException('Coupons are not allowed for this account type.');
		}

		/** @var CouponCode|null $coupon */
		$coupon = $this->entityManager->getRepository(CouponCode::class)->findOneBy([
			'siteId' => $context->siteId,
			'codeNormalized' => CouponCode::normalizeCode($code),
		]);
		if (!$coupon instanceof CouponCode) {
			throw new \DomainException('Coupon code is invalid or not eligible.');
		}

		$settings = $this->settingsRepository->findForSite($context->siteId);
		if ($context->priceListOrAccountDiscountApplied && !$coupon->resolveStackWithPriceLists($settings?->getAllowCouponStackWithPriceLists())) {
			throw new \DomainException('Coupon cannot be combined with account or price list discounts.');
		}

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
			now: new \DateTimeImmutable(),
			accountTypeId: $context->pricingContext->accountTypeId,
		);

		$redemption = $this->redemptionService->redeemInTransaction($coupon, $context->orderId, $evalCtx);

		return [
			'couponRedeemed' => true,
			'couponId' => $coupon->getId(),
			'couponCode' => $coupon->getCodeNormalized(),
			'redemptionId' => $redemption->getId(),
		];
	}

	#[\Override]
	public function postCommitOrderPlaced(OrderPlacementContext $context, array $transactionResult): void
	{
		if (($transactionResult['couponRedeemed'] ?? false) !== true) {
			return;
		}

		$this->auditRecorder->record(
			summary: sprintf('Redeemed coupon %s on order %s', (string) ($transactionResult['couponCode'] ?? ''), $context->orderNumber),
			action: 'ecom_coupon_redeemed',
			objectType: 'ecommerce_coupons',
			objectId: is_int($transactionResult['couponId'] ?? null) ? $transactionResult['couponId'] : null,
			siteId: $context->siteId,
		);
	}
}
