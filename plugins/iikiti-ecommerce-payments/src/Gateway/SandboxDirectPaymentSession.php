<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Gateway;

use iikiti\Extension\EcommercePayments\Contract\DirectPaymentSessionInterface;
use iikiti\Extension\EcommercePayments\Contract\DirectPaymentSessionResult;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deterministic sandbox direct payment session driver strictly gated to non-production environments.
 * Fails closed in `prod` so test credentials can never approve live charges.
 */
final class SandboxDirectPaymentSession implements DirectPaymentSessionInterface
{
	public function __construct(
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'sandbox';
	}

	#[\Override]
	public function createSession(PaymentTransaction $transaction, array $context = []): DirectPaymentSessionResult
	{
		if ('prod' === $this->environment) {
			return new DirectPaymentSessionResult(
				mode: DirectPaymentSessionResult::MODE_MANUAL,
				status: 'failed',
				message: 'Sandbox payment gateway is disabled in production.',
			);
		}

		return new DirectPaymentSessionResult(
			mode: DirectPaymentSessionResult::MODE_MANUAL,
			status: 'pending',
			gatewayReference: 'sbx_'.substr(hash('sha256', $transaction->getIdempotencyKey()), 0, 24),
			message: 'Sandbox payment session created.',
		);
	}

	#[\Override]
	public function confirmSession(PaymentTransaction $transaction, array $context = []): array
	{
		if ('prod' === $this->environment) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Sandbox payment gateway is disabled in production.'];
		}

		$ref = $transaction->getGatewayReference();
		if (null === $ref || !str_starts_with($ref, 'sbx_')) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Invalid sandbox payment reference.'];
		}

		return ['status' => 'captured', 'reference' => $ref, 'message' => 'Sandbox payment captured.'];
	}
}
