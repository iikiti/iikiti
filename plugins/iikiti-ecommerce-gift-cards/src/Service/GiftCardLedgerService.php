<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceGiftCards\Entity\CreditLedgerEntry;
use iikiti\Extension\EcommerceGiftCards\Entity\GiftCard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Address;

/**
 * Concurrency-safe ledger service for Gift Cards using PostgreSQL transaction-scoped advisory locks.
 */
final class GiftCardLedgerService
{
	private const CODE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly EmailSenderInterface $emailSender,
		#[Autowire('%kernel.secret%')]
		private readonly string $appSecret,
	) {
	}

	/**
	 * Issues a new gift card and returns the plaintext code ONCE (never persisted in plaintext).
	 *
	 * @return array{giftCard: GiftCard, code: string}
	 */
	public function issue(
		int $siteId,
		Money $amount,
		?string $recipientEmail = null,
		?\DateTimeImmutable $expiresAt = null,
		?int $issuedOrderId = null,
		string $actorType = 'user',
	): array {
		$rawCode = $this->generateCode();
		$codeHash = $this->hashCode($siteId, $rawCode);

		/** @var GiftCard $card */
		$card = $this->entityManager->wrapInTransaction(function () use (
			$siteId,
			$codeHash,
			$rawCode,
			$amount,
			$recipientEmail,
			$expiresAt,
			$issuedOrderId,
		): GiftCard {
			$giftCard = new GiftCard(
				siteId: $siteId,
				codeHash: $codeHash,
				codeLast4: substr($rawCode, -4),
				currencyCode: $amount->currencyCode,
				initialAmountMinor: $amount->amountMinor,
				recipientEmail: $recipientEmail,
				expiresAt: $expiresAt,
				issuedOrderId: $issuedOrderId,
			);
			$this->entityManager->persist($giftCard);
			$this->entityManager->flush();

			$this->entityManager->persist(new CreditLedgerEntry(
				siteId: $siteId,
				instrumentType: CreditLedgerEntry::INSTRUMENT_GIFT_CARD,
				instrumentId: (int) $giftCard->getId(),
				deltaMinor: $amount->amountMinor,
				balanceAfterMinor: $amount->amountMinor,
				currencyCode: $amount->currencyCode,
				reason: 'issued',
				idempotencyKey: sprintf('gc_issue:%d:%d', $siteId, (int) $giftCard->getId()),
				referenceType: null !== $issuedOrderId ? 'order' : 'admin',
				referenceId: $issuedOrderId,
			));
			$this->entityManager->flush();

			return $giftCard;
		});

		$this->auditRecorder->record(
			summary: sprintf('Issued gift card ending in %s (%s)', $card->getCodeLast4(), $amount->toMajorDecimalString().' '.$amount->currencyCode),
			action: 'ecom_gc_issued',
			objectType: 'ecommerce_gift_cards',
			objectId: $card->getId(),
			siteId: $siteId,
			actorType: $actorType,
		);

		if (null !== $recipientEmail && '' !== trim($recipientEmail)) {
			$this->emailSender->send(new OutboundEmail(
				senderKey: 'ecommerce.gift_card.issued',
				siteId: $siteId,
				recipients: [new Address(strtolower(trim($recipientEmail)))],
				context: [
					'code' => $rawCode,
					'amount' => $amount->toMajorDecimalString(),
					'currency' => $amount->currencyCode,
					'expires_at' => $expiresAt?->format('Y-m-d') ?? 'Never',
				],
				idempotencyKey: sprintf('gc_email:%d:%d', $siteId, (int) $card->getId()),
				deliveryMode: DeliveryMode::Auto,
			));
		}

		return ['giftCard' => $card, 'code' => $rawCode];
	}

	public function findByRawCode(int $siteId, #[\SensitiveParameter] string $rawCode): ?GiftCard
	{
		$normalized = $this->normalizeCode($rawCode);
		if ('' === $normalized) {
			return null;
		}

		/** @var GiftCard|null $card */
		$card = $this->entityManager->getRepository(GiftCard::class)->findOneBy([
			'siteId' => $siteId,
			'codeHash' => $this->hashCode($siteId, $normalized),
		]);

		return $card;
	}

	/**
	 * Debits a gift card atomically inside the caller's active transaction (or starts one).
	 * Uses PostgreSQL transaction-scoped advisory lock + PESSIMISTIC_WRITE + idempotency key.
	 */
	public function debitInTransaction(
		int $siteId,
		int $giftCardId,
		Money $maxAmount,
		string $idempotencyKey,
		string $referenceType,
		int $referenceId,
	): Money {
		$lockKey = sprintf('ecom_gc:%d:%d', $siteId, $giftCardId);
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

		/** @var GiftCard|null $card */
		$card = $this->entityManager->find(GiftCard::class, $giftCardId, LockMode::PESSIMISTIC_WRITE);
		if (null === $card || $card->getSiteId() !== $siteId) {
			return Money::zero($maxAmount->currencyCode);
		}
		// Refresh under row lock so any entity pre-hydrated before locking (e.g. findByRawCode) reflects latest balance.
		$this->entityManager->refresh($card, LockMode::PESSIMISTIC_WRITE);
		if (!$card->isRedeemable()) {
			return Money::zero($maxAmount->currencyCode);
		}
		if ($card->getCurrencyCode() !== $maxAmount->currencyCode) {
			throw new \DomainException('Gift card currency does not match checkout currency.');
		}

		$debitMinor = min($card->getBalanceMinor(), $maxAmount->amountMinor);
		if ($debitMinor <= 0) {
			return Money::zero($maxAmount->currencyCode);
		}

		$card->debit($debitMinor);
		$this->entityManager->persist(new CreditLedgerEntry(
			siteId: $siteId,
			instrumentType: CreditLedgerEntry::INSTRUMENT_GIFT_CARD,
			instrumentId: $giftCardId,
			deltaMinor: -$debitMinor,
			balanceAfterMinor: $card->getBalanceMinor(),
			currencyCode: $card->getCurrencyCode(),
			reason: 'checkout_redeemed',
			idempotencyKey: $idempotencyKey,
			referenceType: $referenceType,
			referenceId: $referenceId,
		));
		$this->entityManager->flush();

		return Money::ofMinor($debitMinor, $maxAmount->currencyCode);
	}

	public function creditInTransaction(
		int $siteId,
		int $giftCardId,
		Money $amount,
		string $idempotencyKey,
		string $reason,
		string $referenceType,
		int $referenceId,
	): Money {
		$lockKey = sprintf('ecom_gc:%d:%d', $siteId, $giftCardId);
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
			return Money::ofMinor(abs($existing->getDeltaMinor()), $amount->currencyCode);
		}

		/** @var GiftCard|null $card */
		$card = $this->entityManager->find(GiftCard::class, $giftCardId, LockMode::PESSIMISTIC_WRITE);
		if (null === $card || $card->getSiteId() !== $siteId) {
			return Money::zero($amount->currencyCode);
		}
		$this->entityManager->refresh($card, LockMode::PESSIMISTIC_WRITE);

		$card->credit($amount->amountMinor);
		$this->entityManager->persist(new CreditLedgerEntry(
			siteId: $siteId,
			instrumentType: CreditLedgerEntry::INSTRUMENT_GIFT_CARD,
			instrumentId: $giftCardId,
			deltaMinor: $amount->amountMinor,
			balanceAfterMinor: $card->getBalanceMinor(),
			currencyCode: $card->getCurrencyCode(),
			reason: $reason,
			idempotencyKey: $idempotencyKey,
			referenceType: $referenceType,
			referenceId: $referenceId,
		));
		$this->entityManager->flush();

		return $amount;
	}

	public function hashCode(int $siteId, #[\SensitiveParameter] string $rawCode): string
	{
		return hash_hmac('sha256', sprintf('gc:%d:%s', $siteId, $this->normalizeCode($rawCode)), $this->appSecret);
	}

	private function normalizeCode(#[\SensitiveParameter] string $code): string
	{
		return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($code)) ?? '');
	}

	private function generateCode(): string
	{
		$alphabet = self::CODE_ALPHABET;
		$max = strlen($alphabet) - 1;
		$chars = [];
		for ($i = 0; $i < 16; ++$i) {
			$chars[] = $alphabet[random_int(0, $max)];
		}

		return implode('', array_slice($chars, 0, 4)).'-'.
			implode('', array_slice($chars, 4, 4)).'-'.
			implode('', array_slice($chars, 8, 4)).'-'.
			implode('', array_slice($chars, 12, 4));
	}
}
