<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Tender;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderContext;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderInterface;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderResult;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyAccount;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyConversionService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;

/**
 * Points-as-tender checkout implementation running atomically inside placeOrder()'s transaction.
 * Priority 90 runs after Gift Cards (200) and Store Credit (100).
 */
final class LoyaltyPointsCheckoutTender implements CheckoutTenderInterface
{
	public function __construct(
		private readonly LoyaltyLedgerService $ledgerService,
		private readonly LoyaltyConversionService $conversionService,
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'loyalty_points';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 90;
	}

	#[\Override]
	public function applyInTransaction(CheckoutTenderContext $context, Money $remainingDue): CheckoutTenderResult
	{
		if (null === $context->userId || $remainingDue->amountMinor <= 0) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		$tenderRequest = null;
		foreach ($context->requestedTenders as $tender) {
			if (($tender['type'] ?? null) === 'loyalty_points') {
				$tenderRequest = $tender;
				break;
			}
		}
		if (null === $tenderRequest) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		if (null !== $this->activationChecker) {
			$site = $this->entityManager->find(Site::class, $context->siteId);
			if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(EcommerceLoyaltyBundle::PLUGIN_SLUG, $site)) {
				return CheckoutTenderResult::none($context->currencyCode);
			}
		}

		/** @var LoyaltyProgram|null $program */
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy([
			'siteId' => $context->siteId,
			'enabled' => true,
		]);
		if (null === $program) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		$maxAllowedMinor = LoyaltyConversionService::computeMaxRedeemableMinor(
			$remainingDue->amountMinor,
			$program->getMaxRedeemPercent(),
		);
		if ($maxAllowedMinor <= 0) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		$account = $this->ledgerService->findAccount($context->siteId, $context->userId);
		$redeemableAvailable = null !== $account && $account->getBalancePoints() > 0 ?
			min($account->getBalancePoints(), $this->ledgerService->getRedeemablePoints($context->siteId, (int) $account->getId())) :
			0;

		$maxPointsForCap = $this->conversionService->moneyToPoints($program, Money::ofMinor($maxAllowedMinor, $context->currencyCode));
		$explicitRequest = false;

		if (is_int($tenderRequest['points'] ?? null) && $tenderRequest['points'] > 0) {
			$requestedPoints = $tenderRequest['points'];
			$explicitRequest = true;
		} elseif (is_int($tenderRequest['amountMinor'] ?? null) && $tenderRequest['amountMinor'] > 0) {
			$targetMinor = min($maxAllowedMinor, $tenderRequest['amountMinor']);
			$requestedPoints = $this->conversionService->moneyToPoints($program, Money::ofMinor($targetMinor, $context->currencyCode));
			$explicitRequest = true;
		} else {
			// Default / "apply max" request clamps cleanly to the customer's unexpired redeemable balance.
			$requestedPoints = min($maxPointsForCap, $redeemableAvailable);
		}

		$pointsToRedeem = min($requestedPoints, $maxPointsForCap);
		if (!$explicitRequest && $pointsToRedeem < $program->getMinRedeemPoints()) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		if ($pointsToRedeem < $program->getMinRedeemPoints() || $pointsToRedeem <= 0) {
			throw new \DomainException(sprintf('Minimum %d %s required to redeem.', $program->getMinRedeemPoints(), $program->getPointsName()));
		}

		$discountMoney = $this->conversionService->pointsToMoney($program, $pointsToRedeem, $context->currencyCode);
		$appliedMinor = min($maxAllowedMinor, $discountMoney->amountMinor);
		if ($appliedMinor <= 0) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		// Recompute points when monetary clamping reduced discount below full point value so customers are not over-debited.
		if ($discountMoney->amountMinor > $appliedMinor) {
			$pointsToRedeem = $this->conversionService->moneyToPoints($program, Money::ofMinor($appliedMinor, $context->currencyCode));
			if ($pointsToRedeem < $program->getMinRedeemPoints()) {
				throw new \DomainException(sprintf('Minimum %d %s required to redeem.', $program->getMinRedeemPoints(), $program->getPointsName()));
			}
		}

		// Throws \DomainException loudly if balance or unexpired FIFO lot total is insufficient.
		$this->ledgerService->debitForRedemptionInTransaction(
			siteId: $context->siteId,
			userId: $context->userId,
			points: $pointsToRedeem,
			idempotencyKey: sprintf('order_lp:%d:%d:%d', $context->siteId, $context->orderId, $context->userId),
			referenceType: 'order',
			referenceId: $context->orderId,
			metadata: [
				'appliedMinor' => $appliedMinor,
				'currencyCode' => $context->currencyCode,
			],
		);

		$appliedMoney = Money::ofMinor($appliedMinor, $context->currencyCode);

		return new CheckoutTenderResult(
			appliedAmount: $appliedMoney,
			adjustments: [[
				'type' => 'loyalty_points',
				'label' => sprintf('Loyalty %s (%d)', $program->getPointsName(), $pointsToRedeem),
				'amountMinor' => $appliedMinor,
				'referenceType' => 'loyalty_points',
				'referenceId' => $context->userId,
			]],
			metadata: [
				'pointsRedeemed' => $pointsToRedeem,
			],
		);
	}

	/**
	 * Restores redeemed points for an incremental refund/cancellation amount (delta).
	 * Acquires the per-account advisory lock BEFORE reading alreadyRefundedPoints.
	 */
	#[\Override]
	public function refundInTransaction(int $siteId, int $orderId, Money $amount, string $idempotencyKey): Money
	{
		return $this->doRefundInTransaction(
			siteId: $siteId,
			orderId: $orderId,
			amountMinor: $amount->amountMinor,
			currencyCode: $amount->currencyCode,
			idempotencyKey: $idempotencyKey,
			orderTotalMinorForCumulative: null,
		);
	}

	/**
	 * Restores redeemed points from a cumulative refunded total (across all payment transactions
	 * on the order). Pro-rates against $orderTotalMinor so sequential partial refunds and
	 * split-tender refunds never over-restore redeemed points.
	 */
	public function refundCumulativeInTransaction(
		int $siteId,
		int $orderId,
		int $orderTotalMinor,
		int $cumulativeRefundedMinor,
		string $currencyCode,
		string $idempotencyKey,
	): Money {
		return $this->doRefundInTransaction(
			siteId: $siteId,
			orderId: $orderId,
			amountMinor: $cumulativeRefundedMinor,
			currencyCode: $currencyCode,
			idempotencyKey: $idempotencyKey,
			orderTotalMinorForCumulative: $orderTotalMinor,
		);
	}

	private function doRefundInTransaction(
		int $siteId,
		int $orderId,
		int $amountMinor,
		string $currencyCode,
		string $idempotencyKey,
		?int $orderTotalMinorForCumulative,
	): Money {
		if ($amountMinor <= 0) {
			return Money::zero($currencyCode);
		}

		/** @var list<LoyaltyLedgerEntry> $debits */
		$debits = $this->entityManager->getRepository(LoyaltyLedgerEntry::class)->findBy([
			'siteId' => $siteId,
			'referenceType' => 'order',
			'referenceId' => $orderId,
			'reason' => LoyaltyLedgerEntry::REASON_ORDER_REDEEM,
		]);
		if ([] === $debits) {
			return Money::zero($currencyCode);
		}

		$totalRedeemedPoints = 0;
		$totalAppliedMinor = 0;
		$accountId = 0;
		foreach ($debits as $debit) {
			$totalRedeemedPoints += abs($debit->getDeltaPoints());
			$meta = $debit->getMetadata();
			$totalAppliedMinor += is_int($meta['appliedMinor'] ?? null) ? $meta['appliedMinor'] : 0;
			$accountId = $debit->getAccountId();
		}
		if ($accountId <= 0 || $totalRedeemedPoints <= 0) {
			return Money::zero($currencyCode);
		}

		/** @var LoyaltyAccount|null $account */
		$account = $this->entityManager->find(LoyaltyAccount::class, $accountId);
		if (null === $account || $account->getSiteId() !== $siteId) {
			return Money::zero($currencyCode);
		}

		// Acquire per-account advisory lock BEFORE querying alreadyRefundedPoints to eliminate TOCTOU races.
		$this->ledgerService->acquireAccountLock($siteId, $account->getUserId());

		$alreadyRefundedPoints = (int) $this->entityManager->getConnection()->fetchOne(
			sprintf(
				'SELECT COALESCE(SUM(delta_points), 0)
				FROM %s
				WHERE site_id = :siteId AND reference_type = :refType AND reference_id = :refId AND reason = :reason',
				$this->tableNames->resolve('ecommerce_loyalty_ledger'),
			),
			[
				'siteId' => $siteId,
				'refType' => 'order',
				'refId' => $orderId,
				'reason' => LoyaltyLedgerEntry::REASON_ORDER_REDEEM_REFUND,
			],
		);

		$remainingRefundablePoints = max(0, $totalRedeemedPoints - $alreadyRefundedPoints);
		if ($remainingRefundablePoints <= 0) {
			return Money::zero($currencyCode);
		}

		if (null !== $orderTotalMinorForCumulative && $orderTotalMinorForCumulative > 0) {
			$clampedCumulative = min($orderTotalMinorForCumulative, $amountMinor);
			$targetCumulativePoints = $clampedCumulative >= $orderTotalMinorForCumulative ?
				$totalRedeemedPoints :
				intdiv(LoyaltyConversionService::safeMul($totalRedeemedPoints, $clampedCumulative), $orderTotalMinorForCumulative);
			$pointsToRestore = min($remainingRefundablePoints, max(0, $targetCumulativePoints - $alreadyRefundedPoints));
			$refundedMinor = $totalAppliedMinor > 0 ?
				intdiv(LoyaltyConversionService::safeMul($totalAppliedMinor, $pointsToRestore), $totalRedeemedPoints) :
				0;
		} elseif ($totalAppliedMinor <= 0 || $amountMinor >= $totalAppliedMinor) {
			$pointsToRestore = $remainingRefundablePoints;
			$refundedMinor = max(0, min($amountMinor, $totalAppliedMinor));
		} else {
			$proRata = intdiv(LoyaltyConversionService::safeMul($totalRedeemedPoints, $amountMinor), $totalAppliedMinor);
			$pointsToRestore = min($remainingRefundablePoints, max(0, $proRata));
			$refundedMinor = $amountMinor;
		}

		if ($pointsToRestore <= 0) {
			return Money::zero($currencyCode);
		}

		/** @var LoyaltyProgram|null $program */
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy(['siteId' => $siteId]);
		$expiresAt = null;
		if (null !== $program && null !== $program->getDefaultExpiryDays()) {
			$days = min(30, $program->getDefaultExpiryDays());
			$expiresAt = new \DateTimeImmutable()->modify(sprintf('+%d days', $days));
		}

		$this->ledgerService->restoreRedeemedInTransaction(
			siteId: $siteId,
			userId: $account->getUserId(),
			points: $pointsToRestore,
			idempotencyKey: sprintf('%s:lp:%d', $idempotencyKey, $orderId),
			orderId: $orderId,
			expiresAt: $expiresAt,
			refundedMinor: $refundedMinor,
		);

		return Money::ofMinor($refundedMinor, $currencyCode);
	}
}
