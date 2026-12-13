<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Tender;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderContext;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderInterface;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderResult;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceGiftCards\Entity\CreditLedgerEntry;
use iikiti\Extension\EcommerceGiftCards\Service\GiftCardLedgerService;

final class GiftCardCheckoutTender implements CheckoutTenderInterface
{
	public function __construct(
		private readonly GiftCardLedgerService $ledgerService,
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'gift_card';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 200;
	}

	#[\Override]
	public function applyInTransaction(CheckoutTenderContext $context, Money $remainingDue): CheckoutTenderResult
	{
		if ($remainingDue->amountMinor <= 0) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		// Resolve all requested gift cards and sort by ID deterministically to avoid advisory-lock deadlocks.
		$cards = [];
		foreach ($context->requestedTenders as $tender) {
			if (($tender['type'] ?? null) !== 'gift_card' || !is_string($tender['code'] ?? null)) {
				continue;
			}
			$card = $this->ledgerService->findByRawCode($context->siteId, $tender['code']);
			if (null !== $card && null !== $card->getId()) {
				$cards[$card->getId()] = $card;
			}
		}
		ksort($cards);

		$totalApplied = 0;
		$adjustments = [];
		$remaining = $remainingDue->amountMinor;

		foreach ($cards as $cardId => $card) {
			if ($remaining <= 0) {
				break;
			}
			$applied = $this->ledgerService->debitInTransaction(
				siteId: $context->siteId,
				giftCardId: $cardId,
				maxAmount: Money::ofMinor($remaining, $context->currencyCode),
				idempotencyKey: sprintf('order_gc:%d:%d:%d', $context->siteId, $context->orderId, $cardId),
				referenceType: 'order',
				referenceId: $context->orderId,
			);
			if ($applied->amountMinor <= 0) {
				continue;
			}
			$totalApplied += $applied->amountMinor;
			$remaining -= $applied->amountMinor;
			$adjustments[] = [
				'type' => 'gift_card',
				'label' => sprintf('Gift Card (•••• %s)', $card->getCodeLast4()),
				'amountMinor' => $applied->amountMinor,
				'referenceType' => 'gift_card',
				'referenceId' => $cardId,
			];
		}

		return new CheckoutTenderResult(
			appliedAmount: Money::ofMinor($totalApplied, $context->currencyCode),
			adjustments: $adjustments,
			metadata: ['giftCardIds' => array_keys($cards)],
		);
	}

	#[\Override]
	public function refundInTransaction(int $siteId, int $orderId, Money $amount, string $idempotencyKey): Money
	{
		/** @var list<CreditLedgerEntry> $debits */
		$debits = $this->entityManager->getRepository(CreditLedgerEntry::class)->findBy([
			'siteId' => $siteId,
			'instrumentType' => CreditLedgerEntry::INSTRUMENT_GIFT_CARD,
			'referenceType' => 'order',
			'referenceId' => $orderId,
			'reason' => 'checkout_redeemed',
		]);
		usort($debits, static fn (CreditLedgerEntry $a, CreditLedgerEntry $b): int => $a->getInstrumentId() <=> $b->getInstrumentId());

		$refunded = 0;
		$remaining = $amount->amountMinor;
		foreach ($debits as $debit) {
			if ($remaining <= 0) {
				break;
			}
			$toRefund = min($remaining, abs($debit->getDeltaMinor()));
			if ($toRefund <= 0) {
				continue;
			}
			$credited = $this->ledgerService->creditInTransaction(
				siteId: $siteId,
				giftCardId: $debit->getInstrumentId(),
				amount: Money::ofMinor($toRefund, $amount->currencyCode),
				idempotencyKey: sprintf('%s:gc:%d', $idempotencyKey, $debit->getInstrumentId()),
				reason: 'checkout_refunded',
				referenceType: 'order',
				referenceId: $orderId,
			);
			$refunded += $credited->amountMinor;
			$remaining -= $credited->amountMinor;
		}

		return Money::ofMinor($refunded, $amount->currencyCode);
	}
}
