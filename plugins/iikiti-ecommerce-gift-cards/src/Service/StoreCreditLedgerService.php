<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceGiftCards\Entity\CreditLedgerEntry;
use iikiti\Extension\EcommerceGiftCards\Entity\StoreCreditAccount;

final class StoreCreditLedgerService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	public function getBalance(int $siteId, int $userId, string $currencyCode): Money
	{
		$currency = strtoupper(trim($currencyCode));
		/** @var StoreCreditAccount|null $account */
		$account = $this->entityManager->getRepository(StoreCreditAccount::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
			'currencyCode' => $currency,
		]);

		return Money::ofMinor(null !== $account ? $account->getBalanceMinor() : 0, $currency);
	}

	public function credit(
		int $siteId,
		int $userId,
		Money $amount,
		string $idempotencyKey,
		string $reason = 'admin_adjustment',
		?string $referenceType = null,
		?int $referenceId = null,
		string $actorType = 'user',
	): StoreCreditAccount {
		/** @var StoreCreditAccount $account */
		$account = $this->entityManager->wrapInTransaction(fn (): StoreCreditAccount => $this->creditInTransaction(
			$siteId,
			$userId,
			$amount,
			$idempotencyKey,
			$reason,
			$referenceType,
			$referenceId,
		));

		$this->auditRecorder->record(
			summary: sprintf('Credited store credit for user #%d by %s %s (%s)', $userId, $amount->toMajorDecimalString(), $amount->currencyCode, $reason),
			action: 'ecom_sc_adjusted',
			objectType: 'ecommerce_store_credit_accounts',
			objectId: $account->getId(),
			siteId: $siteId,
			actorType: $actorType,
		);

		return $account;
	}

	public function creditInTransaction(
		int $siteId,
		int $userId,
		Money $amount,
		string $idempotencyKey,
		string $reason,
		?string $referenceType = null,
		?int $referenceId = null,
	): StoreCreditAccount {
		$lockKey = sprintf('ecom_sc:%d:%d:%s', $siteId, $userId, $amount->currencyCode);
		$this->entityManager->getConnection()->executeStatement(
			'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
			['lockKey' => $lockKey],
		);

		/** @var StoreCreditAccount|null $account */
		$account = $this->entityManager->createQueryBuilder()->
			select('a')->
			from(StoreCreditAccount::class, 'a')->
			where('a.siteId = :siteId AND a.userId = :userId AND a.currencyCode = :currency')->
			setParameter('siteId', $siteId)->
			setParameter('userId', $userId)->
			setParameter('currency', $amount->currencyCode)->
			getQuery()->
			setHint(Query::HINT_REFRESH, true)->
			setLockMode(LockMode::PESSIMISTIC_WRITE)->
			getOneOrNullResult();

		if (null === $account) {
			$account = new StoreCreditAccount($siteId, $userId, $amount->currencyCode);
			$this->entityManager->persist($account);
			$this->entityManager->flush();
		}

		/** @var CreditLedgerEntry|null $existing */
		$existing = $this->entityManager->getRepository(CreditLedgerEntry::class)->findOneBy([
			'siteId' => $siteId,
			'idempotencyKey' => $idempotencyKey,
		]);
		if (null !== $existing) {
			return $account;
		}

		$account->credit($amount->amountMinor);
		$this->entityManager->persist(new CreditLedgerEntry(
			siteId: $siteId,
			instrumentType: CreditLedgerEntry::INSTRUMENT_STORE_CREDIT,
			instrumentId: (int) $account->getId(),
			deltaMinor: $amount->amountMinor,
			balanceAfterMinor: $account->getBalanceMinor(),
			currencyCode: $amount->currencyCode,
			reason: $reason,
			idempotencyKey: $idempotencyKey,
			referenceType: $referenceType,
			referenceId: $referenceId,
		));
		$this->entityManager->flush();

		return $account;
	}

	public function debitInTransaction(
		int $siteId,
		int $userId,
		Money $maxAmount,
		string $idempotencyKey,
		string $referenceType,
		int $referenceId,
	): Money {
		$lockKey = sprintf('ecom_sc:%d:%d:%s', $siteId, $userId, $maxAmount->currencyCode);
		$this->entityManager->getConnection()->executeStatement(
			'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
			['lockKey' => $lockKey],
		);

		/** @var CreditLedgerEntry|null $existing */
		$existing = $this->entityManager->getRepository(CreditLedgerEntry::class)->findOneBy([
			'siteId' => $siteId,
			'idempotencyKey' => $idempotencyKey,
		]);
		if (null !== $existing) {
			return Money::ofMinor(abs($existing->getDeltaMinor()), $maxAmount->currencyCode);
		}

		/** @var StoreCreditAccount|null $account */
		$account = $this->entityManager->createQueryBuilder()->
			select('a')->
			from(StoreCreditAccount::class, 'a')->
			where('a.siteId = :siteId AND a.userId = :userId AND a.currencyCode = :currency')->
			setParameter('siteId', $siteId)->
			setParameter('userId', $userId)->
			setParameter('currency', $maxAmount->currencyCode)->
			getQuery()->
			setHint(Query::HINT_REFRESH, true)->
			setLockMode(LockMode::PESSIMISTIC_WRITE)->
			getOneOrNullResult();

		if (null === $account || $account->getBalanceMinor() <= 0) {
			return Money::zero($maxAmount->currencyCode);
		}

		$debitMinor = min($account->getBalanceMinor(), $maxAmount->amountMinor);
		$account->debit($debitMinor);
		$this->entityManager->persist(new CreditLedgerEntry(
			siteId: $siteId,
			instrumentType: CreditLedgerEntry::INSTRUMENT_STORE_CREDIT,
			instrumentId: (int) $account->getId(),
			deltaMinor: -$debitMinor,
			balanceAfterMinor: $account->getBalanceMinor(),
			currencyCode: $account->getCurrencyCode(),
			reason: 'checkout_redeemed',
			idempotencyKey: $idempotencyKey,
			referenceType: $referenceType,
			referenceId: $referenceId,
		));
		$this->entityManager->flush();

		return Money::ofMinor($debitMinor, $maxAmount->currencyCode);
	}
}
