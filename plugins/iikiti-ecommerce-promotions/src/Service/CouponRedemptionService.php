<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\EcommercePromotions\Entity\CouponCode;
use iikiti\Extension\EcommercePromotions\Entity\PromotionRedemption;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Atomic, race-safe coupon redemption service using conditional SQL UPDATE and pg_advisory_xact_lock.
 */
final class CouponRedemptionService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly CouponEligibilityEvaluator $evaluator,
		#[Autowire('%kernel.secret%')]
		private readonly string $appSecret,
	) {
	}

	public function deriveCustomerKey(int $siteId, ?int $userId, ?string $normalizedEmail): string
	{
		$subject = null !== $userId ? sprintf('u:%d:%d', $siteId, $userId) : sprintf('e:%d:%s', $siteId, strtolower(trim((string) $normalizedEmail)));

		return hash_hmac('sha256', $subject, $this->appSecret);
	}

	public function deriveEmailHash(int $siteId, ?string $normalizedEmail): ?string
	{
		if (null === $normalizedEmail || '' === trim($normalizedEmail)) {
			return null;
		}

		return hash_hmac('sha256', sprintf('email:%d:%s', $siteId, strtolower(trim($normalizedEmail))), $this->appSecret);
	}

	/**
	 * Atomically validates and redeems a coupon inside the caller's active DB transaction.
	 */
	public function redeemInTransaction(
		CouponCode $coupon,
		int $orderId,
		CouponEvaluationContext $context,
	): PromotionRedemption {
		$couponId = $coupon->getId();
		if (null === $couponId) {
			throw new \InvalidArgumentException('Coupon must be persisted before redemption.');
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$customerKey = $this->deriveCustomerKey($context->siteId, $context->userId, $context->email);
		$emailHash = $this->deriveEmailHash($context->siteId, $context->email);

		// Acquire transaction-scoped advisory locks in deterministic sorted order for both customerKey and emailHash.
		$lockKeys = [sprintf('ecom_coupon:%d:c:%s', $couponId, $customerKey)];
		if (null !== $emailHash) {
			$lockKeys[] = sprintf('ecom_coupon:%d:e:%s', $couponId, $emailHash);
		}
		sort($lockKeys, SORT_STRING);
		foreach ($lockKeys as $lockKey) {
			$conn->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => $lockKey],
			);
		}

		$existingCount = (int) $conn->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s.ecommerce_promotion_redemptions WHERE coupon_id = :couponId AND (customer_key = :customerKey OR (:emailHash IS NOT NULL AND customer_email_hash = :emailHash))', $qSchema),
			[
				'couponId' => $couponId,
				'customerKey' => $customerKey,
				'emailHash' => $emailHash,
			],
		);

		$enrichedContext = new CouponEvaluationContext(
			siteId: $context->siteId,
			isAuthenticated: $context->isAuthenticated,
			userId: $context->userId,
			userGroupIds: $context->userGroupIds,
			email: $context->email,
			phone: $context->phone,
			cartSubtotalMinor: $context->cartSubtotalMinor,
			totalItemQuantity: $context->totalItemQuantity,
			productIds: $context->productIds,
			taxonomyTermIds: $context->taxonomyTermIds,
			isFirstOrder: $context->isFirstOrder,
			customerRedemptionCount: $existingCount,
			now: $context->now ?? new \DateTimeImmutable(),
			accountTypeId: $context->accountTypeId,
		);

		if (!$this->evaluator->isEligible($coupon, $enrichedContext)) {
			throw new \DomainException('Coupon code is invalid or not eligible.');
		}

		$nowStr = ($enrichedContext->now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s');
		$affected = $conn->executeStatement(
			sprintf('UPDATE %s.ecommerce_coupons SET used_count = used_count + 1 WHERE id = :id AND site_id = :siteId AND enabled = TRUE AND (starts_at IS NULL OR starts_at <= :now) AND (expires_at IS NULL OR expires_at >= :now) AND (max_uses IS NULL OR used_count < max_uses)', $qSchema),
			[
				'id' => $couponId,
				'siteId' => $context->siteId,
				'now' => $nowStr,
			],
		);

		if (1 !== $affected) {
			throw new \DomainException('Coupon code is invalid or not eligible.');
		}

		$redemption = new PromotionRedemption(
			siteId: $context->siteId,
			couponId: $couponId,
			orderId: $orderId,
			customerKey: $customerKey,
			customerEmailHash: $emailHash,
			enforceSingleUse: 1 === $coupon->getMaxUsesPerCustomer(),
		);
		$this->entityManager->persist($redemption);
		$this->entityManager->flush();

		return $redemption;
	}
}
