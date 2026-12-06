<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Gateway;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Contract\PaymentGatewayInterface;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deterministic sandbox gateway for dev/test environments only.
 * Strictly fails closed in prod.
 */
final readonly class TestSandboxGateway implements PaymentGatewayInterface
{
	public function __construct(
		#[Autowire('%kernel.environment%')]
		private string $environment = 'test',
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'test_sandbox';
	}

	#[\Override]
	public function supportsRefunds(): bool
	{
		return true;
	}

	#[\Override]
	public function authorize(PaymentTransaction $transaction, array $context = []): array
	{
		$this->assertNonProduction();

		if (($context['simulate_decline'] ?? false) === true) {
			return [
				'status' => PaymentTransaction::STATE_FAILED,
				'reference' => null,
				'message' => 'Simulated card decline.',
			];
		}

		return [
			'status' => PaymentTransaction::STATE_AUTHORIZED,
			'reference' => 'sbx_auth_'.$transaction->getIdempotencyKey(),
			'message' => 'Sandbox authorization succeeded.',
		];
	}

	#[\Override]
	public function capture(PaymentTransaction $transaction, ?Money $amount = null): array
	{
		$this->assertNonProduction();

		return [
			'status' => PaymentTransaction::STATE_CAPTURED,
			'reference' => 'sbx_cap_'.$transaction->getIdempotencyKey(),
			'message' => 'Sandbox capture succeeded.',
		];
	}

	#[\Override]
	public function void(PaymentTransaction $transaction): array
	{
		$this->assertNonProduction();

		return [
			'status' => PaymentTransaction::STATE_VOIDED,
			'reference' => $transaction->getGatewayReference(),
			'message' => 'Sandbox void succeeded.',
		];
	}

	#[\Override]
	public function refund(PaymentTransaction $transaction, Money $amount, string $idempotencyKey, ?string $reason = null): array
	{
		$this->assertNonProduction();

		return [
			'status' => PaymentTransaction::STATE_REFUNDED,
			'reference' => 'sbx_ref_'.$idempotencyKey,
			'message' => $reason ?? 'Sandbox refund succeeded.',
		];
	}

	private function assertNonProduction(): void
	{
		if ('prod' === $this->environment) {
			throw new \LogicException('TestSandboxGateway cannot be used in production.');
		}
	}
}
