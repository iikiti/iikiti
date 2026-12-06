<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Gateway;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Contract\PaymentGatewayInterface;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;

/**
 * Reference driver for offline/manual payments (bank transfer, purchase order, invoice).
 */
final readonly class ManualPaymentGateway implements PaymentGatewayInterface
{
	#[\Override]
	public function getCode(): string
	{
		return 'manual';
	}

	#[\Override]
	public function supportsRefunds(): bool
	{
		return true;
	}

	#[\Override]
	public function authorize(PaymentTransaction $transaction, array $context = []): array
	{
		return [
			'status' => PaymentTransaction::STATE_AUTHORIZED,
			'reference' => 'manual_auth_'.$transaction->getIdempotencyKey(),
			'message' => 'Awaiting manual payment confirmation.',
		];
	}

	#[\Override]
	public function capture(PaymentTransaction $transaction, ?Money $amount = null): array
	{
		return [
			'status' => PaymentTransaction::STATE_CAPTURED,
			'reference' => $transaction->getGatewayReference() ?? 'manual_cap_'.$transaction->getIdempotencyKey(),
			'message' => 'Manual payment marked as captured.',
		];
	}

	#[\Override]
	public function void(PaymentTransaction $transaction): array
	{
		return [
			'status' => PaymentTransaction::STATE_VOIDED,
			'reference' => $transaction->getGatewayReference(),
			'message' => 'Manual payment authorization voided.',
		];
	}

	#[\Override]
	public function refund(PaymentTransaction $transaction, Money $amount, string $idempotencyKey, ?string $reason = null): array
	{
		return [
			'status' => PaymentTransaction::STATE_REFUNDED,
			'reference' => 'manual_ref_'.$idempotencyKey,
			'message' => $reason ?? 'Manual refund recorded.',
		];
	}
}
