<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Tender;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderContext;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderInterface;
use iikiti\Extension\EcommerceCore\Contract\CheckoutTenderResult;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceGiftCards\Entity\CreditLedgerEntry;
use iikiti\Extension\EcommerceGiftCards\Entity\StoreCreditAccount;
use iikiti\Extension\EcommerceGiftCards\Service\StoreCreditLedgerService;

final class StoreCreditCheckoutTender implements CheckoutTenderInterface
{
	public function __construct(
		private readonly StoreCreditLedgerService $ledgerService,
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'store_credit';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 100;
	}

	#[\Override]
	public function applyInTransaction(CheckoutTenderContext $context, Money $remainingDue): CheckoutTenderResult
	{
		if (null === $context->userId || $remainingDue->amountMinor <= 0) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		$requestedMinor = null;
		foreach ($context->requestedTenders as $tender) {
			if (($tender['type'] ?? null) === 'store_credit') {
				$requestedMinor = is_int($tender['amountMinor'] ?? null) && $tender['amountMinor'] > 0
					? min($remainingDue->amountMinor, $tender['amountMinor'])
					: $remainingDue->amountMinor;
				break;
			}
		}
		if (null === $requestedMinor) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		$applied = $this->ledgerService->debitInTransaction(
			siteId: $context->siteId,
			userId: $context->userId,
			maxAmount: Money::ofMinor($requestedMinor, $context->currencyCode),
			idempotencyKey: sprintf('order_sc:%d:%d:%d', $context->siteId, $context->orderId, $context->userId),
			referenceType: 'order',
			referenceId: $context->orderId,
		);

		if ($applied->amountMinor <= 0) {
			return CheckoutTenderResult::none($context->currencyCode);
		}

		return new CheckoutTenderResult(
			appliedAmount: $applied,
			adjustments: [[
				'type' => 'store_credit',
				'label' => 'Store Credit',
				'amountMinor' => $applied->amountMinor,
				'referenceType' => 'store_credit',
				'referenceId' => $context->userId,
			]],
		);
	}

	#[\Override]
	public function refundInTransaction(int $siteId, int $orderId, Money $amount, string $idempotencyKey): Money
	{
		/** @var list<CreditLedgerEntry> $debits */
		$debits = $this->entityManager->getRepository(CreditLedgerEntry::class)->findBy([
			'siteId' => $siteId,
			'instrumentType' => CreditLedgerEntry::INSTRUMENT_STORE_CREDIT,
			'referenceType' => 'order',
			'referenceId' => $orderId,
			'reason' => 'checkout_redeemed',
		]);

		$refunded = 0;
		$remaining = $amount->amountMinor;
		foreach ($debits as $debit) {
			if ($remaining <= 0) {
				break;
			}
			/** @var StoreCreditAccount|null $account */
			$account = $this->entityManager->find(StoreCreditAccount::class, $debit->getInstrumentId());
			if (null === $account) {
				continue;
			}
			$toRefund = min($remaining, abs($debit->getDeltaMinor()));
			$this->ledgerService->creditInTransaction(
				siteId: $siteId,
				userId: $account->getUserId(),
				amount: Money::ofMinor($toRefund, $amount->currencyCode),
				idempotencyKey: sprintf('%s:sc:%d', $idempotencyKey, (int) $account->getId()),
				reason: 'checkout_refunded',
				referenceType: 'order',
				referenceId: $orderId,
			);
			$refunded += $toRefund;
			$remaining -= $toRefund;
		}

		return Money::ofMinor($refunded, $amount->currencyCode);
	}
}
