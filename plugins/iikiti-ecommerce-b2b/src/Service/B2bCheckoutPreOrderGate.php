<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommerceB2b\Entity\B2bPurchaseApproval;
use iikiti\Extension\EcommerceCore\Contract\CheckoutGateResult;
use iikiti\Extension\EcommerceCore\Contract\CheckoutPreOrderGateInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementContext;

/**
 * Intercepts B2B checkout BEFORE Order creation or inventory reservation:
 *   - Fails closed on net_terms for guests, B2C users, or suspended/inactive companies.
 *   - Hard-denies orders exceeding spending_limit_per_order_minor.
 *   - Holds orders exceeding approval_threshold_minor or monthly_spending_limit_minor as a
 *     pending B2bPurchaseApproval (HTTP 202), creating ZERO orders or inventory locks.
 */
final readonly class B2bCheckoutPreOrderGate implements CheckoutPreOrderGateInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 100;
	}

	#[\Override]
	public function evaluate(OrderPlacementContext $context, array $requestPayload): CheckoutGateResult
	{
		$paymentMethod = is_string($context->metadata['paymentMethod'] ?? null) ? $context->metadata['paymentMethod'] : 'standard';
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(EcommerceB2bBundle::PLUGIN_SLUG)) {
			if ('net_terms' === $paymentMethod) {
				return CheckoutGateResult::deny('net_terms_not_available', 'Net payment terms are not enabled for this site.', 403);
			}

			return CheckoutGateResult::allow();
		}

		$companyId = $context->pricingContext->companyId;
		$userId = $context->userId;
		if (null === $companyId || null === $userId) {
			if ('net_terms' === $paymentMethod) {
				return CheckoutGateResult::deny('net_terms_not_eligible', 'Net payment terms require an active B2B company account.', 403);
			}

			return CheckoutGateResult::allow();
		}

		return ProfilerTimer::measure('iikiti.ecommerce.b2b.checkout_gate', function () use ($context, $companyId, $userId, $paymentMethod): CheckoutGateResult {
			/** @var B2bCompany|null $company */
			$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy([
				'id' => $companyId,
				'siteId' => $context->siteId,
			]);
			/** @var B2bCompanyMember|null $member */
			$member = $this->entityManager->getRepository(B2bCompanyMember::class)->findOneBy([
				'siteId' => $context->siteId,
				'companyId' => $companyId,
				'userId' => $userId,
			]);
			if (!$company instanceof B2bCompany || !$company->isActive() || !$member instanceof B2bCompanyMember || !$member->isActive()) {
				return CheckoutGateResult::deny('b2b_account_inactive', 'Your company account or buyer profile is not active.', 403);
			}

			$poNumber = is_string($context->metadata['poNumber'] ?? null) && '' !== trim($context->metadata['poNumber']) ? trim($context->metadata['poNumber']) : null;
			$shippingFeeMinor = is_int($context->metadata['shippingFeeMinor'] ?? null) ? $context->metadata['shippingFeeMinor'] : 0;
			$discountMinor = is_int($context->metadata['discountMinor'] ?? null) ? $context->metadata['discountMinor'] : 0;
			$taxMinor = is_int($context->metadata['taxMinor'] ?? null) ? $context->metadata['taxMinor'] : 0;
			$estimatedTotalMinor = max(0, $context->subtotalMinor - $discountMinor + $shippingFeeMinor + $taxMinor);

			if ('net_terms' === $paymentMethod) {
				if (strtoupper($company->getCurrencyCode()) !== strtoupper($context->currencyCode)) {
					return CheckoutGateResult::deny('currency_mismatch', 'Order currency does not match company credit currency.', 422);
				}
				if (!$company->isNetTermsEnabled()) {
					return CheckoutGateResult::deny('net_terms_disabled', 'Net payment terms are not enabled for this company.', 403);
				}
				if (!$member->isCanPlacePo()) {
					return CheckoutGateResult::deny('po_not_permitted', 'Your buyer role is not permitted to place Purchase Orders.', 403);
				}
				if ($company->isPoRequired() && null === $poNumber) {
					return CheckoutGateResult::deny('po_number_required', 'A Purchase Order (PO) number is required.', 422);
				}
				if ($company->getCreditUsedMinor() + $estimatedTotalMinor > $company->getCreditLimitMinor()) {
					return CheckoutGateResult::deny('credit_limit_exceeded', 'This order exceeds your company available credit limit.', 409, [
						'creditLimitMinor' => $company->getCreditLimitMinor(),
						'creditUsedMinor' => $company->getCreditUsedMinor(),
						'creditAvailableMinor' => $company->getCreditAvailableMinor(),
					]);
				}
			}

			$perOrderLimit = $member->getSpendingLimitPerOrderMinor();
			if (null !== $perOrderLimit && $estimatedTotalMinor > $perOrderLimit) {
				return CheckoutGateResult::deny('spending_limit_exceeded', 'This order exceeds your per-order spending limit.', 403);
			}

			$requiresApproval = false;
			$approvalThreshold = $member->getApprovalThresholdMinor();
			if (null !== $approvalThreshold && $estimatedTotalMinor > $approvalThreshold) {
				$requiresApproval = true;
			}

			$monthlyLimit = $member->getMonthlySpendingLimitMinor();
			if (!$requiresApproval && null !== $monthlyLimit) {
				if (null !== $member->getId()) {
					$this->entityManager->lock($member, LockMode::PESSIMISTIC_WRITE);
				}
				$monthSpend = $this->getMonthSpendMinor($context->siteId, $companyId, $userId);
				if ($monthSpend + $estimatedTotalMinor > $monthlyLimit) {
					$requiresApproval = true;
				}
			}

			if (!$requiresApproval) {
				return CheckoutGateResult::allow();
			}

			$snapshot = [
				'customerEmail' => $context->customerEmail,
				'customerPhone' => $context->customerPhone,
				'appliedCouponCode' => $context->appliedCouponCode,
				'priceListOrAccountDiscountApplied' => $context->priceListOrAccountDiscountApplied,
				'fulfillmentMode' => $context->metadata['fulfillmentMode'] ?? 'shipping',
				'fulfillmentSelection' => $context->metadata['fulfillmentSelection'] ?? [],
				'shippingFeeMinor' => $shippingFeeMinor,
				'shippingFeeLabel' => $context->metadata['shippingFeeLabel'] ?? 'Shipping',
				'destination' => $context->metadata['destination'] ?? ['country' => ''],
				'vatId' => $context->metadata['vatId'] ?? null,
				'lines' => $context->orderLineSnapshots,
				'subtotalMinor' => $context->subtotalMinor,
			];

			$approval = new B2bPurchaseApproval(
				siteId: $context->siteId,
				companyId: $companyId,
				requestedByUserId: $userId,
				cartId: $context->cartId,
				poNumber: $poNumber,
				paymentMethodCode: $paymentMethod,
				cartSnapshotJson: $snapshot,
				estimatedTotalMinor: $estimatedTotalMinor,
				currencyCode: $context->currencyCode,
				expiresAt: new \DateTimeImmutable('+7 days'),
			);
			$this->entityManager->persist($approval);
			try {
				$this->entityManager->flush();
			} catch (UniqueConstraintViolationException) {
				return CheckoutGateResult::deny('approval_already_pending', 'An approval request is already pending for this cart.', 409);
			}

			return CheckoutGateResult::holdPendingApproval([
				'approvalId' => $approval->getId(),
				'companyId' => $companyId,
				'estimatedTotalMinor' => $estimatedTotalMinor,
				'currencyCode' => $context->currencyCode,
				'expiresAt' => $approval->getExpiresAt()->format(\DateTimeInterface::ATOM),
			]);
		}, 'ecommerce');
	}

	private function getMonthSpendMinor(int $siteId, int $companyId, int $userId): int
	{
		$conn = $this->entityManager->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$monthStart = new \DateTimeImmutable('first day of this month 00:00:00 UTC')->format(\DateTimeInterface::ATOM);

		return (int) $conn->fetchOne(
			sprintf(
				"SELECT COALESCE(SUM(o.total_minor), 0) FROM %1\$s.ecommerce_b2b_order_meta m INNER JOIN %1\$s.ecommerce_orders o ON o.id = m.order_id WHERE m.site_id = :siteId AND m.company_id = :companyId AND m.ordered_by_user_id = :userId AND m.created_at >= :monthStart AND o.state <> 'cancelled'",
				$q,
			),
			['siteId' => $siteId, 'companyId' => $companyId, 'userId' => $userId, 'monthStart' => $monthStart],
		);
	}
}
