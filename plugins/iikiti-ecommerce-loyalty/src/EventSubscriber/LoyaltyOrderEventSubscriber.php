<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceCore\Event\OrderModifiedEvent;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Pipeline\LoyaltyPipelineProvider;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyConversionService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;
use iikiti\Extension\EcommerceLoyalty\Tender\LoyaltyPointsCheckoutTender;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Handles order-lifecycle point accrual, redemption audit/pipeline emission, first-order milestones,
 * cumulative partial-refund clawbacks (allowing negative balance), and exact pro-rata redemption
 * restoration on payment refund or admin cancellation.
 */
final readonly class LoyaltyOrderEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private LoyaltyLedgerService $ledgerService,
		private LoyaltyConversionService $conversionService,
		private LoyaltyTierEvaluatorService $tierEvaluator,
		private LoyaltyPointsCheckoutTender $checkoutTender,
		private AuditRecorder $auditRecorder,
		private DatabaseTableNameResolver $tableNames,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			OrderPlacedEvent::class => 'onOrderPlaced',
			PaymentStateChangedEvent::class => 'onPaymentStateChanged',
			OrderModifiedEvent::class => 'onOrderModified',
		];
	}

	public function onOrderPlaced(OrderPlacedEvent $event): void
	{
		if (null === $event->userId) {
			return;
		}

		$this->emitRedemptionEventIfAny($event->siteId, $event->orderId, $event->userId);

		if ('paid' !== $event->orderState) {
			return;
		}

		$this->earnForOrder($event->siteId, $event->orderId, $event->userId);
	}

	public function onPaymentStateChanged(PaymentStateChangedEvent $event): void
	{
		if (null === $event->orderId) {
			return;
		}

		$order = $this->fetchOrderRow($event->siteId, $event->orderId);
		if (null === $order || null === $order['user_id']) {
			return;
		}

		if ('captured' === $event->toState) {
			$this->earnForOrder($event->siteId, $event->orderId, $order['user_id']);

			return;
		}

		if (in_array($event->toState, ['refunded', 'partially_refunded', 'voided'], true)) {
			$this->handleRefundOrVoid(
				siteId: $event->siteId,
				orderId: $event->orderId,
				userId: $order['user_id'],
				orderTotalMinor: $order['total_minor'],
				currencyCode: $order['currency_code'],
				isFullRefund: in_array($event->toState, ['refunded', 'voided'], true),
				transactionId: $event->transactionId,
			);
		}
	}

	public function onOrderModified(OrderModifiedEvent $event): void
	{
		if (!in_array($event->modificationType, ['self_cancel', 'admin_cancel'], true)) {
			return;
		}

		$order = $this->fetchOrderRow($event->siteId, $event->orderId);
		if (null === $order || null === $order['user_id']) {
			return;
		}

		$siteId = $event->siteId;
		$orderId = $event->orderId;
		$userId = $order['user_id'];
		$totalMinor = $order['total_minor'];
		$currencyCode = $order['currency_code'];
		$modificationType = $event->modificationType;

		$clawbackEntry = $this->entityManager->wrapInTransaction(function () use ($siteId, $orderId, $userId, $totalMinor, $currencyCode, $modificationType): ?LoyaltyLedgerEntry {
			$this->ledgerService->acquireAccountLock($siteId, $userId);

			// OrderAdminController::cancelOrder() does not invoke CheckoutTenderInterface::refundInTransaction(),
			// so explicitly restore redeemed loyalty points on admin_cancel (idempotent cap prevents double refund).
			if ('admin_cancel' === $modificationType) {
				$this->checkoutTender->refundCumulativeInTransaction(
					siteId: $siteId,
					orderId: $orderId,
					orderTotalMinor: $totalMinor,
					cumulativeRefundedMinor: $totalMinor,
					currencyCode: $currencyCode,
					idempotencyKey: sprintf('cancel:%d:loyalty_points', $orderId),
				);
			}

			return $this->clawbackDeltaInTransaction(
				siteId: $siteId,
				orderId: $orderId,
				userId: $userId,
				orderTotalMinor: $totalMinor,
				cumulativeRefundedMinor: $totalMinor,
				idempotencyKey: sprintf('order_clawback:%d:%d:cancel:%s', $siteId, $orderId, $modificationType),
			);
		});

		if (null !== $clawbackEntry) {
			$this->auditRecorder->record(
				summary: sprintf('Clawed back %d loyalty points on %s for order #%d', abs($clawbackEntry->getDeltaPoints()), $modificationType, $orderId),
				action: 'ecom_loyalty_points_clawback',
				objectType: 'ecommerce_orders',
				objectId: $orderId,
				siteId: $siteId,
				actorType: 'system',
			);
			$this->tierEvaluator->evaluateAndSync($siteId, $userId, actorType: 'system');
		}
	}

	private function emitRedemptionEventIfAny(int $siteId, int $orderId, int $userId): void
	{
		/** @var LoyaltyLedgerEntry|null $redeemEntry */
		$redeemEntry = $this->entityManager->getRepository(LoyaltyLedgerEntry::class)->findOneBy([
			'siteId' => $siteId,
			'referenceType' => 'order',
			'referenceId' => $orderId,
			'reason' => LoyaltyLedgerEntry::REASON_ORDER_REDEEM,
		]);
		if (null === $redeemEntry) {
			return;
		}

		$this->auditRecorder->record(
			summary: sprintf('Redeemed %d loyalty points on order #%d', abs($redeemEntry->getDeltaPoints()), $orderId),
			action: 'ecom_loyalty_points_redeemed',
			objectType: 'ecommerce_orders',
			objectId: $orderId,
			siteId: $siteId,
			actorType: 'system',
		);

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			LoyaltyPipelineProvider::TRIGGER_POINTS_REDEEMED,
			[
				'site_id' => $siteId,
				'user_id' => $userId,
				'order_id' => $orderId,
				'points' => abs($redeemEntry->getDeltaPoints()),
				'balance_after' => $redeemEntry->getBalanceAfterPoints(),
			],
		);
	}

	private function earnForOrder(int $siteId, int $orderId, int $userId): void
	{
		if (null !== $this->activationChecker) {
			$site = $this->entityManager->find(Site::class, $siteId);
			if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(EcommerceLoyaltyBundle::PLUGIN_SLUG, $site)) {
				return;
			}
		}

		/** @var LoyaltyProgram|null $program */
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy([
			'siteId' => $siteId,
			'enabled' => true,
		]);
		if (null === $program) {
			return;
		}

		$order = $this->fetchOrderRow($siteId, $orderId);
		if (null === $order) {
			return;
		}

		$eligibleMinor = $this->computeEligibleSpendMinor($orderId, $order['total_minor'], $program);
		if ($eligibleMinor <= 0) {
			return;
		}

		$eligibleMoney = Money::ofMinor($eligibleMinor, $order['currency_code']);
		$baseSpend = $this->conversionService->toBaseCurrency($program, $eligibleMoney);
		$multiplierBps = $this->tierEvaluator->resolveCurrentTierMultiplierBps($siteId, $userId);
		$points = $this->conversionService->calculateEarnPoints($program, $eligibleMoney, $multiplierBps);
		if ($points <= 0) {
			return;
		}

		$expiresAt = null !== $program->getDefaultExpiryDays() ?
			new \DateTimeImmutable()->modify(sprintf('+%d days', $program->getDefaultExpiryDays())) :
			null;

		$idempotencyKey = sprintf('order_earn:%d:%d', $siteId, $orderId);
		$result = $this->ledgerService->creditWithStatus(
			siteId: $siteId,
			userId: $userId,
			points: $points,
			reason: LoyaltyLedgerEntry::REASON_ORDER_EARN,
			idempotencyKey: $idempotencyKey,
			qualifyingPoints: $points,
			qualifyingSpendMinor: $baseSpend->amountMinor,
			referenceType: 'order',
			referenceId: $orderId,
			expiresAt: $expiresAt,
			metadata: ['multiplierBps' => $multiplierBps],
			actorType: 'system',
			auditAction: 'ecom_loyalty_points_earned',
		);

		if (!$result['created']) {
			return;
		}

		if ($program->getMilestoneFirstOrderPoints() > 0) {
			$this->awardFirstOrderMilestone($siteId, $userId, $orderId, $program);
		}

		$this->tierEvaluator->evaluateAndSync($siteId, $userId, actorType: 'system');

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			LoyaltyPipelineProvider::TRIGGER_POINTS_EARNED,
			[
				'site_id' => $siteId,
				'user_id' => $userId,
				'order_id' => $orderId,
				'points' => $result['entry']->getDeltaPoints(),
				'balance_after' => $result['entry']->getBalanceAfterPoints(),
				'reason' => LoyaltyLedgerEntry::REASON_ORDER_EARN,
			],
		);
	}

	private function handleRefundOrVoid(
		int $siteId,
		int $orderId,
		int $userId,
		int $orderTotalMinor,
		string $currencyCode,
		bool $isFullRefund,
		int $transactionId,
	): void {
		$clawbackEntry = $this->entityManager->wrapInTransaction(function () use ($siteId, $orderId, $userId, $orderTotalMinor, $currencyCode, $isFullRefund, $transactionId): ?LoyaltyLedgerEntry {
			$this->ledgerService->acquireAccountLock($siteId, $userId);

			$cumulativeRefunded = $isFullRefund ?
				$orderTotalMinor :
				$this->fetchCumulativeRefundedMinor($siteId, $orderId);

			$cumulativeRefunded = min($orderTotalMinor, max(0, $cumulativeRefunded));

			// Restore redeemed points proportionally against order total (cumulative, never over-restoring on split/partial refunds).
			if ($cumulativeRefunded > 0) {
				$this->checkoutTender->refundCumulativeInTransaction(
					siteId: $siteId,
					orderId: $orderId,
					orderTotalMinor: $orderTotalMinor,
					cumulativeRefundedMinor: $cumulativeRefunded,
					currencyCode: $currencyCode,
					idempotencyKey: sprintf('pay_refund:%d:%d:%d:%d', $siteId, $orderId, $transactionId, $cumulativeRefunded),
				);
			}

			return $this->clawbackDeltaInTransaction(
				siteId: $siteId,
				orderId: $orderId,
				userId: $userId,
				orderTotalMinor: $orderTotalMinor,
				cumulativeRefundedMinor: $cumulativeRefunded,
				idempotencyKey: sprintf('order_clawback:%d:%d:%d:%d', $siteId, $orderId, $transactionId, $cumulativeRefunded),
			);
		});

		if (null !== $clawbackEntry) {
			$this->auditRecorder->record(
				summary: sprintf('Clawed back %d loyalty points on payment refund for order #%d', abs($clawbackEntry->getDeltaPoints()), $orderId),
				action: 'ecom_loyalty_points_clawback',
				objectType: 'ecommerce_orders',
				objectId: $orderId,
				siteId: $siteId,
				actorType: 'system',
			);
			$this->tierEvaluator->evaluateAndSync($siteId, $userId, actorType: 'system');
		}
	}

	private function clawbackDeltaInTransaction(
		int $siteId,
		int $orderId,
		int $userId,
		int $orderTotalMinor,
		int $cumulativeRefundedMinor,
		string $idempotencyKey,
	): ?LoyaltyLedgerEntry {
		if ($orderTotalMinor <= 0 || $cumulativeRefundedMinor <= 0) {
			return null;
		}

		/** @var LoyaltyLedgerEntry|null $earnEntry */
		$earnEntry = $this->entityManager->getRepository(LoyaltyLedgerEntry::class)->findOneBy([
			'siteId' => $siteId,
			'idempotencyKey' => sprintf('order_earn:%d:%d', $siteId, $orderId),
		]);
		if (null === $earnEntry || $earnEntry->getDeltaPoints() <= 0) {
			return null;
		}

		$originalEarned = $earnEntry->getDeltaPoints();
		$targetCumulativeClawback = $cumulativeRefundedMinor >= $orderTotalMinor ?
			$originalEarned :
			intdiv($originalEarned * $cumulativeRefundedMinor, $orderTotalMinor);

		$sums = $this->entityManager->getConnection()->fetchAssociative(
			sprintf(
				'SELECT COALESCE(SUM(delta_points), 0) AS clawed_points,
					COALESCE(SUM(qualifying_spend_minor), 0) AS clawed_spend
				FROM %s
				WHERE site_id = :siteId AND reference_type = :refType AND reference_id = :refId AND reason = :reason',
				$this->tableNames->resolve('ecommerce_loyalty_ledger'),
			),
			[
				'siteId' => $siteId,
				'refType' => 'order',
				'refId' => $orderId,
				'reason' => LoyaltyLedgerEntry::REASON_ORDER_EARN_CLAWBACK,
			],
		);

		$alreadyClawedBack = abs((int) ($sums['clawed_points'] ?? 0));
		$deltaClawback = $targetCumulativeClawback - $alreadyClawedBack;
		if ($deltaClawback <= 0) {
			return null;
		}

		$targetSpendClawback = $cumulativeRefundedMinor >= $orderTotalMinor ?
			$earnEntry->getQualifyingSpendMinor() :
			intdiv($earnEntry->getQualifyingSpendMinor() * $cumulativeRefundedMinor, $orderTotalMinor);
		$alreadyClawedSpend = abs((int) ($sums['clawed_spend'] ?? 0));
		$deltaSpendClawback = max(0, $targetSpendClawback - $alreadyClawedSpend);

		return $this->ledgerService->clawbackInTransaction(
			siteId: $siteId,
			userId: $userId,
			clawbackPoints: $deltaClawback,
			idempotencyKey: $idempotencyKey,
			referenceType: 'order',
			referenceId: $orderId,
			refundedSpendBaseMinor: $deltaSpendClawback,
			preferredEarnLotId: $earnEntry->getId(),
			metadata: ['cumulativeRefundedMinor' => $cumulativeRefundedMinor],
		);
	}

	private function awardFirstOrderMilestone(int $siteId, int $userId, int $orderId, LoyaltyProgram $program): void
	{
		$milestoneKey = sprintf('milestone_first_order:%d:%d', $siteId, $userId);
		$expiresAt = null !== $program->getDefaultExpiryDays() ?
			new \DateTimeImmutable()->modify(sprintf('+%d days', $program->getDefaultExpiryDays())) :
			null;

		$this->ledgerService->credit(
			siteId: $siteId,
			userId: $userId,
			points: $program->getMilestoneFirstOrderPoints(),
			reason: LoyaltyLedgerEntry::REASON_MILESTONE_FIRST_ORDER,
			idempotencyKey: $milestoneKey,
			qualifyingPoints: $program->getMilestoneFirstOrderPoints(),
			referenceType: 'order',
			referenceId: $orderId,
			expiresAt: $expiresAt,
			actorType: 'system',
			auditAction: 'ecom_loyalty_points_earned',
		);
	}

	private function computeEligibleSpendMinor(int $orderId, int $orderTotalMinor, LoyaltyProgram $program): int
	{
		$conn = $this->entityManager->getConnection();
		/** @var list<array{type: string, amount_minor: int|string}> $adjustments */
		$adjustments = $conn->fetchAllAssociative(
			sprintf('SELECT type, amount_minor FROM %s WHERE order_id = :orderId', $this->tableNames->resolve('ecommerce_order_adjustments')),
			['orderId' => $orderId],
		);

		$eligible = $orderTotalMinor;
		foreach ($adjustments as $adj) {
			$type = $adj['type'];
			$absAmount = abs((int) $adj['amount_minor']);
			if ('loyalty_points' === $type) {
				$eligible -= $absAmount;
			} elseif ('tax' === $type && !$program->isEarnOnTax()) {
				$eligible -= $absAmount;
			} elseif (in_array($type, ['shipping', 'pickup_fee'], true) && !$program->isEarnOnShipping()) {
				$eligible -= $absAmount;
			}
		}

		return max(0, $eligible);
	}

	/**
	 * @return array{user_id: ?int, total_minor: int, currency_code: string}|null
	 */
	private function fetchOrderRow(int $siteId, int $orderId): ?array
	{
		$row = $this->entityManager->getConnection()->fetchAssociative(
			sprintf('SELECT user_id, total_minor, currency_code FROM %s WHERE site_id = :siteId AND id = :orderId', $this->tableNames->resolve('ecommerce_orders')),
			['siteId' => $siteId, 'orderId' => $orderId],
		);
		if (false === $row) {
			return null;
		}

		return [
			'user_id' => null !== $row['user_id'] ? (int) $row['user_id'] : null,
			'total_minor' => (int) $row['total_minor'],
			'currency_code' => (string) $row['currency_code'],
		];
	}

	private function fetchCumulativeRefundedMinor(int $siteId, int $orderId): int
	{
		return (int) $this->entityManager->getConnection()->fetchOne(
			sprintf('SELECT COALESCE(SUM(refunded_minor), 0) FROM %s WHERE site_id = :siteId AND order_id = :orderId', $this->tableNames->resolve('ecommerce_payment_transactions')),
			['siteId' => $siteId, 'orderId' => $orderId],
		);
	}
}
