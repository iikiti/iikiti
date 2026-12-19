<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Gateway;

use iikiti\Extension\EcommercePayments\Contract\DirectPaymentSessionInterface;
use iikiti\Extension\EcommercePayments\Contract\DirectPaymentSessionResult;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;

/**
 * Offline/manual direct payment session driver (e.g. check, invoice, pay-at-pickup).
 * Transitions to `authorized` awaiting manual back-office capture.
 */
final class ManualDirectPaymentSession implements DirectPaymentSessionInterface
{
	#[\Override]
	public function getCode(): string
	{
		return 'manual';
	}

	#[\Override]
	public function createSession(PaymentTransaction $transaction, array $context = []): DirectPaymentSessionResult
	{
		return new DirectPaymentSessionResult(
			mode: DirectPaymentSessionResult::MODE_MANUAL,
			status: 'authorized',
			gatewayReference: 'manual_'.substr(hash('sha256', $transaction->getIdempotencyKey()), 0, 24),
			message: 'Manual payment recorded; awaiting verification.',
		);
	}

	#[\Override]
	public function confirmSession(PaymentTransaction $transaction, array $context = []): array
	{
		$ref = $transaction->getGatewayReference();
		if (null === $ref || '' === trim($ref)) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Missing manual payment reference.'];
		}

		return ['status' => 'authorized', 'reference' => $ref, 'message' => 'Manual payment pending verification.'];
	}
}
