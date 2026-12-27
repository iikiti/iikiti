<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyAccount;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLotConsumption;

/**
 * Advisory-locked, FIFO lot-backed loyalty points ledger.
 *
 * Maintains the accounting invariant:
 *   SUM(remaining_points) == max(0, balance_points)
 * across every mutation (credit/debt settlement, FIFO redemption, negative-balance clawback,
 * redemption restoration, and lot expiration).
 */
final class LoyaltyLedgerService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	/**
	 * Pure helper computing how a positive credit splits between settling existing negative
	 * balance (debt) and forming a new positive redeemable lot.
	 *
	 * @return array{debtSettled: int, remainingPoints: int, newBalance: int}
	 */
	public static function computeCreditSplit(int $previousBalance, int $creditPoints): array
	{
		if ($creditPoints <= 0) {
			throw new \InvalidArgumentException('Credit points must be positive.');
		}

		$debtSettled = $previousBalance < 0 ? min($creditPoints, abs($previousBalance)) : 0;

		return [
			'debtSettled' => $debtSettled,
			'remainingPoints' => $creditPoints - $debtSettled,
			'newBalance' => $previousBalance + $creditPoints,
		];
	}

	public function acquireAccountLock(int $siteId, int $userId): LoyaltyAccount
	{
		$lockKey = sprintf('ecom_loyalty:%d:%d', $siteId, $userId);
		$this->entityManager->getConnection()->executeStatement(
			'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
			['lockKey' => $lockKey],
		);

		/** @var LoyaltyAccount|null $account */
		$account = $this->entityManager->createQueryBuilder()->
			select('a')->
			from(LoyaltyAccount::class, 'a')->
			where('a.siteId = :siteId AND a.userId = :userId')->
			setParameter('siteId', $siteId)->
			setParameter('userId', $userId)->
			getQuery()->
			setHint(Query::HINT_REFRESH, true)->
			setLockMode(LockMode::PESSIMISTIC_WRITE)->
			getOneOrNullResult();

		if (null === $account) {
			$account = new LoyaltyAccount($siteId, $userId);
			$this->entityManager->persist($account);
			$this->entityManager->flush();
		}

		return $account;
	}

	public function findAccount(int $siteId, int $userId): ?LoyaltyAccount
	{
		/** @var LoyaltyAccount|null $account */
		$account = $this->entityManager->getRepository(LoyaltyAccount::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
		]);

		return $account;
	}

	public function getRedeemablePoints(int $siteId, int $accountId, ?\DateTimeImmutable $now = null): int
	{
		$now ??= new \DateTimeImmutable();
		$sum = $this->entityManager->getConnection()->fetchOne(
			sprintf(
				'SELECT COALESCE(SUM(remaining_points), 0)
				FROM %s
				WHERE site_id = :siteId
					AND account_id = :accountId
					AND remaining_points > 0
					AND (expires_at IS NULL OR expires_at > :now)',
				$this->tableNames->resolve('ecommerce_loyalty_ledger'),
			),
			[
				'siteId' => $siteId,
				'accountId' => $accountId,
				'now' => $now->format(\DateTimeInterface::ATOM),
			],
		);

		return max(0, (int) $sum);
	}

	/**
	 * @param array<string, mixed>|null $metadata
	 *
	 * @return array{entry: LoyaltyLedgerEntry, created: bool}
	 */
	public function creditWithStatus(
		int $siteId,
		int $userId,
		int $points,
		string $reason,
		string $idempotencyKey,
		int $qualifyingPoints = 0,
		int $qualifyingSpendMinor = 0,
		?string $referenceType = null,
		?int $referenceId = null,
		?\DateTimeImmutable $expiresAt = null,
		?array $metadata = null,
		bool $countAsEarned = true,
		string $actorType = 'system',
		string $auditAction = 'ecom_loyalty_points_earned',
	): array {
		/** @var array{entry: LoyaltyLedgerEntry, created: bool} $result */
		$result = $this->entityManager->wrapInTransaction(fn (): array => $this->creditInTransactionWithStatus(
			siteId: $siteId,
			userId: $userId,
			points: $points,
			reason: $reason,
			idempotencyKey: $idempotencyKey,
			qualifyingPoints: $qualifyingPoints,
			qualifyingSpendMinor: $qualifyingSpendMinor,
			referenceType: $referenceType,
			referenceId: $referenceId,
			expiresAt: $expiresAt,
			metadata: $metadata,
			countAsEarned: $countAsEarned,
		));

		if ($result['created']) {
			$this->auditRecorder->record(
				summary: sprintf('Credited %d loyalty points to user #%d (%s)', $points, $userId, $reason),
				action: $auditAction,
				objectType: 'ecommerce_loyalty_accounts',
				objectId: $result['entry']->getAccountId(),
				siteId: $siteId,
				actorType: $actorType,
			);
		}

		return $result;
	}

	/**
	 * @param array<string, mixed>|null $metadata
	 */
	public function credit(
		int $siteId,
		int $userId,
		int $points,
		string $reason,
		string $idempotencyKey,
		int $qualifyingPoints = 0,
		int $qualifyingSpendMinor = 0,
		?string $referenceType = null,
		?int $referenceId = null,
		?\DateTimeImmutable $expiresAt = null,
		?array $metadata = null,
		bool $countAsEarned = true,
		string $actorType = 'system',
		string $auditAction = 'ecom_loyalty_points_earned',
	): LoyaltyLedgerEntry {
		return $this->creditWithStatus(
			siteId: $siteId,
			userId: $userId,
			points: $points,
			reason: $reason,
			idempotencyKey: $idempotencyKey,
			qualifyingPoints: $qualifyingPoints,
			qualifyingSpendMinor: $qualifyingSpendMinor,
			referenceType: $referenceType,
			referenceId: $referenceId,
			expiresAt: $expiresAt,
			metadata: $metadata,
			countAsEarned: $countAsEarned,
			actorType: $actorType,
			auditAction: $auditAction,
		)['entry'];
	}

	/**
	 * @param array<string, mixed>|null $metadata
	 *
	 * @return array{entry: LoyaltyLedgerEntry, created: bool}
	 */
	public function creditInTransactionWithStatus(
		int $siteId,
		int $userId,
		int $points,
		string $reason,
		string $idempotencyKey,
		int $qualifyingPoints = 0,
		int $qualifyingSpendMinor = 0,
		?string $referenceType = null,
		?int $referenceId = null,
		?\DateTimeImmutable $expiresAt = null,
		?array $metadata = null,
		bool $countAsEarned = true,
	): array {
		$account = $this->acquireAccountLock($siteId, $userId);

		$existing = $this->findByIdempotencyKey($siteId, $idempotencyKey);
		if (null !== $existing) {
			return ['entry' => $existing, 'created' => false];
		}

		$split = self::computeCreditSplit($account->getBalancePoints(), $points);
		$meta = $metadata ?? [];
		if ($split['debtSettled'] > 0) {
			$meta['debtSettled'] = $split['debtSettled'];
		}

		$account->applyDelta($points, countAsEarned: $countAsEarned);
		$entry = new LoyaltyLedgerEntry(
			siteId: $siteId,
			accountId: (int) $account->getId(),
			deltaPoints: $points,
			balanceAfterPoints: $account->getBalancePoints(),
			remainingPoints: $split['remainingPoints'],
			reason: $reason,
			idempotencyKey: $idempotencyKey,
			qualifyingPoints: $qualifyingPoints,
			qualifyingSpendMinor: $qualifyingSpendMinor,
			referenceType: $referenceType,
			referenceId: $referenceId,
			expiresAt: $expiresAt,
			metadataJson: [] !== $meta ? $meta : null,
		);
		$this->entityManager->persist($entry);
		$this->entityManager->flush();

		return ['entry' => $entry, 'created' => true];
	}

	/**
	 * @param array<string, mixed>|null $metadata
	 */
	public function creditInTransaction(
		int $siteId,
		int $userId,
		int $points,
		string $reason,
		string $idempotencyKey,
		int $qualifyingPoints = 0,
		int $qualifyingSpendMinor = 0,
		?string $referenceType = null,
		?int $referenceId = null,
		?\DateTimeImmutable $expiresAt = null,
		?array $metadata = null,
		bool $countAsEarned = true,
	): LoyaltyLedgerEntry {
		return $this->creditInTransactionWithStatus(
			siteId: $siteId,
			userId: $userId,
			points: $points,
			reason: $reason,
			idempotencyKey: $idempotencyKey,
			qualifyingPoints: $qualifyingPoints,
			qualifyingSpendMinor: $qualifyingSpendMinor,
			referenceType: $referenceType,
			referenceId: $referenceId,
			expiresAt: $expiresAt,
			metadata: $metadata,
			countAsEarned: $countAsEarned,
		)['entry'];
	}

	/**
	 * Redeems points FIFO across unexpired lots under advisory lock.
	 * Throws \DomainException if balance or unexpired lot total is insufficient.
	 *
	 * @param array<string, mixed>|null $metadata
	 */
	public function debitForRedemptionInTransaction(
		int $siteId,
		int $userId,
		int $points,
		string $idempotencyKey,
		string $referenceType,
		int $referenceId,
		?array $metadata = null,
		?\DateTimeImmutable $now = null,
	): LoyaltyLedgerEntry {
		if ($points <= 0) {
			throw new \InvalidArgumentException('Redemption points must be positive.');
		}

		$account = $this->acquireAccountLock($siteId, $userId);
		$existing = $this->findByIdempotencyKey($siteId, $idempotencyKey);
		if (null !== $existing) {
			return $existing;
		}

		if ($account->getBalancePoints() < $points) {
			throw new \DomainException(sprintf('Insufficient loyalty points balance (%d available, %d requested).', $account->getBalancePoints(), $points));
		}

		$now ??= new \DateTimeImmutable();
		$lots = $this->fetchActiveLotsForUpdate($siteId, (int) $account->getId(), $now);
		$available = 0;
		foreach ($lots as $lot) {
			$available += $lot->getRemainingPoints();
		}
		if ($available < $points) {
			throw new \DomainException(sprintf('Insufficient unexpired loyalty points (%d available, %d requested).', $available, $points));
		}

		$account->applyDelta(-$points, countAsRedeemed: true);
		$debitEntry = new LoyaltyLedgerEntry(
			siteId: $siteId,
			accountId: (int) $account->getId(),
			deltaPoints: -$points,
			balanceAfterPoints: $account->getBalancePoints(),
			remainingPoints: 0,
			reason: LoyaltyLedgerEntry::REASON_ORDER_REDEEM,
			idempotencyKey: $idempotencyKey,
			referenceType: $referenceType,
			referenceId: $referenceId,
			metadataJson: $metadata,
		);
		$this->entityManager->persist($debitEntry);
		$this->entityManager->flush();

		$this->consumeLotsFifo($siteId, (int) $debitEntry->getId(), $lots, $points);
		$this->entityManager->flush();

		return $debitEntry;
	}

	/**
	 * Claws back earned points on order refund/cancel. Consumes the original order earn lot
	 * first, then FIFO unexpired lots. Allows balance_points to go negative (debt recouped
	 * automatically from future positive earnings).
	 *
	 * @param array<string, mixed>|null $metadata
	 */
	public function clawbackInTransaction(
		int $siteId,
		int $userId,
		int $clawbackPoints,
		string $idempotencyKey,
		string $referenceType,
		int $referenceId,
		int $refundedSpendBaseMinor = 0,
		?int $preferredEarnLotId = null,
		?array $metadata = null,
		?\DateTimeImmutable $now = null,
		string $reason = LoyaltyLedgerEntry::REASON_ORDER_EARN_CLAWBACK,
		bool $qualifying = true,
	): LoyaltyLedgerEntry {
		if ($clawbackPoints <= 0) {
			throw new \InvalidArgumentException('Clawback points must be positive.');
		}

		$now ??= new \DateTimeImmutable();
		$account = $this->acquireAccountLock($siteId, $userId);
		$existing = $this->findByIdempotencyKey($siteId, $idempotencyKey);
		if (null !== $existing) {
			return $existing;
		}

		// Sweep any overdue expired lots inline first so SUM(remaining_points) == max(0, balance_points) holds
		// even when a clawback lands before the daily expiry cron runs.
		$this->expireLotsForAccountInTransaction($siteId, $userId, $now);

		$lots = $this->fetchActiveLotsForUpdate($siteId, (int) $account->getId(), $now, $preferredEarnLotId);

		$available = 0;
		foreach ($lots as $lot) {
			$available += $lot->getRemainingPoints();
		}
		$toConsumeFromLots = min($clawbackPoints, $available);
		$debtCreated = $clawbackPoints - $toConsumeFromLots;

		$meta = $metadata ?? [];
		if ($debtCreated > 0) {
			$meta['debtCreated'] = $debtCreated;
		}

		$account->applyDelta(-$clawbackPoints);
		$debitEntry = new LoyaltyLedgerEntry(
			siteId: $siteId,
			accountId: (int) $account->getId(),
			deltaPoints: -$clawbackPoints,
			balanceAfterPoints: $account->getBalancePoints(),
			remainingPoints: 0,
			reason: $reason,
			idempotencyKey: $idempotencyKey,
			qualifyingPoints: $qualifying ? -$clawbackPoints : 0,
			qualifyingSpendMinor: $qualifying ? -$refundedSpendBaseMinor : 0,
			referenceType: $referenceType,
			referenceId: $referenceId,
			metadataJson: [] !== $meta ? $meta : null,
		);
		$this->entityManager->persist($debitEntry);
		$this->entityManager->flush();

		if ($toConsumeFromLots > 0) {
			$this->consumeLotsFifo($siteId, (int) $debitEntry->getId(), $lots, $toConsumeFromLots);
			$this->entityManager->flush();
		}

		return $debitEntry;
	}

	/**
	 * Restores redeemed points for a cancelled or refunded order. Non-qualifying for VIP tiers.
	 */
	public function restoreRedeemedInTransaction(
		int $siteId,
		int $userId,
		int $points,
		string $idempotencyKey,
		int $orderId,
		?\DateTimeImmutable $expiresAt = null,
		?int $refundedMinor = null,
	): LoyaltyLedgerEntry {
		$meta = null !== $refundedMinor ? ['refundedMinor' => $refundedMinor] : null;

		return $this->creditInTransaction(
			siteId: $siteId,
			userId: $userId,
			points: $points,
			reason: LoyaltyLedgerEntry::REASON_ORDER_REDEEM_REFUND,
			idempotencyKey: $idempotencyKey,
			qualifyingPoints: 0,
			qualifyingSpendMinor: 0,
			referenceType: 'order',
			referenceId: $orderId,
			expiresAt: $expiresAt,
			metadata: $meta,
			countAsEarned: false,
		);
	}

	/**
	 * Expires all untouched remaining points on lots whose expires_at <= $now for one account.
	 */
	public function expireLotsForAccountInTransaction(
		int $siteId,
		int $userId,
		\DateTimeImmutable $now,
	): ?LoyaltyLedgerEntry {
		$account = $this->acquireAccountLock($siteId, $userId);
		/** @var list<LoyaltyLedgerEntry> $expiredLots */
		$expiredLots = $this->entityManager->createQueryBuilder()->
			select('l')->
			from(LoyaltyLedgerEntry::class, 'l')->
			where('l.siteId = :siteId AND l.accountId = :accountId AND l.remainingPoints > 0 AND l.expiresAt IS NOT NULL AND l.expiresAt <= :now')->
			orderBy('l.expiresAt', 'ASC')->
			addOrderBy('l.id', 'ASC')->
			setParameter('siteId', $siteId)->
			setParameter('accountId', $account->getId())->
			setParameter('now', $now)->
			getQuery()->
			setLockMode(LockMode::PESSIMISTIC_WRITE)->
			getResult();

		if ([] === $expiredLots) {
			return null;
		}

		$totalExpired = 0;
		$maxLotId = 0;
		foreach ($expiredLots as $lot) {
			$totalExpired += $lot->getRemainingPoints();
			$maxLotId = max($maxLotId, (int) $lot->getId());
		}
		if ($totalExpired <= 0) {
			return null;
		}

		$idempotencyKey = sprintf('expiry:%d:%d:%s:%d', $siteId, (int) $account->getId(), $now->format('Y-m-d'), $maxLotId);
		$existing = $this->findByIdempotencyKey($siteId, $idempotencyKey);
		if (null !== $existing) {
			return $existing;
		}

		$account->applyDelta(-$totalExpired);
		$debitEntry = new LoyaltyLedgerEntry(
			siteId: $siteId,
			accountId: (int) $account->getId(),
			deltaPoints: -$totalExpired,
			balanceAfterPoints: $account->getBalancePoints(),
			remainingPoints: 0,
			reason: LoyaltyLedgerEntry::REASON_POINTS_EXPIRED,
			idempotencyKey: $idempotencyKey,
			referenceType: 'expiry_batch',
			referenceId: $maxLotId,
		);
		$this->entityManager->persist($debitEntry);
		$this->entityManager->flush();

		$this->consumeLotsFifo($siteId, (int) $debitEntry->getId(), $expiredLots, $totalExpired);
		$this->entityManager->flush();

		return $debitEntry;
	}

	/**
	 * @return list<LoyaltyLedgerEntry>
	 */
	private function fetchActiveLotsForUpdate(
		int $siteId,
		int $accountId,
		\DateTimeImmutable $now,
		?int $preferredLotId = null,
	): array {
		$qb = $this->entityManager->createQueryBuilder()->
			select('l')->
			from(LoyaltyLedgerEntry::class, 'l')->
			where('l.siteId = :siteId AND l.accountId = :accountId AND l.remainingPoints > 0 AND (l.expiresAt IS NULL OR l.expiresAt > :now)')->
			setParameter('siteId', $siteId)->
			setParameter('accountId', $accountId)->
			setParameter('now', $now)->
			orderBy('l.expiresAt', 'ASC')->
			addOrderBy('l.id', 'ASC');

		/** @var list<LoyaltyLedgerEntry> $lots */
		$lots = $qb->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult();

		// PostgreSQL orders NULLS LAST by default on ASC, so sort explicitly in PHP to be 100% deterministic.
		usort($lots, static function (LoyaltyLedgerEntry $a, LoyaltyLedgerEntry $b) use ($preferredLotId): int {
			if (null !== $preferredLotId) {
				$aPref = $a->getId() === $preferredLotId ? 0 : 1;
				$bPref = $b->getId() === $preferredLotId ? 0 : 1;
				if ($aPref !== $bPref) {
					return $aPref <=> $bPref;
				}
			}

			$aExp = $a->getExpiresAt()?->getTimestamp();
			$bExp = $b->getExpiresAt()?->getTimestamp();
			if (null === $aExp && null !== $bExp) {
				return 1;
			}
			if (null !== $aExp && null === $bExp) {
				return -1;
			}
			if ($aExp !== $bExp) {
				return $aExp <=> $bExp;
			}

			return ((int) $a->getId()) <=> ((int) $b->getId());
		});

		return $lots;
	}

	/**
	 * @param list<LoyaltyLedgerEntry> $lots
	 */
	private function consumeLotsFifo(int $siteId, int $debitLedgerId, array $lots, int $pointsToConsume): void
	{
		$remaining = $pointsToConsume;
		foreach ($lots as $lot) {
			if ($remaining <= 0) {
				break;
			}
			$take = min($remaining, $lot->getRemainingPoints());
			if ($take <= 0) {
				continue;
			}
			$lot->consumeRemaining($take);
			$this->entityManager->persist(new LoyaltyLotConsumption(
				siteId: $siteId,
				debitLedgerId: $debitLedgerId,
				earnLedgerId: (int) $lot->getId(),
				consumedPoints: $take,
			));
			$remaining -= $take;
		}
	}

	private function findByIdempotencyKey(int $siteId, string $idempotencyKey): ?LoyaltyLedgerEntry
	{
		/** @var LoyaltyLedgerEntry|null $existing */
		$existing = $this->entityManager->getRepository(LoyaltyLedgerEntry::class)->findOneBy([
			'siteId' => $siteId,
			'idempotencyKey' => $idempotencyKey,
		]);

		return $existing;
	}
}
