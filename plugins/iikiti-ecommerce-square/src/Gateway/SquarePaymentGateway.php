<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Gateway;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver;
use iikiti\Extension\EcommercePayments\Contract\PaymentGatewayInterface;
use iikiti\Extension\EcommercePayments\Contract\RecurringBillingGatewayInterface;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;

final readonly class SquarePaymentGateway implements PaymentGatewayInterface, RecurringBillingGatewayInterface
{
	public function __construct(
		private GatewayCredentialResolver $credentialResolver,
		private SquareSdkAdapterInterface $adapter,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'square';
	}

	#[\Override]
	public function supportsRefunds(): bool
	{
		return true;
	}

	#[\Override]
	public function getBillingAuthority(): string
	{
		return self::AUTHORITY_APP_DRIVEN;
	}

	#[\Override]
	public function authorize(PaymentTransaction $transaction, array $context = []): array
	{
		$creds = $this->resolveCredentials($transaction->getSiteId(), $context);
		if (null === $creds) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Square credentials are not configured.'];
		}

		return $this->adapter->authorize($creds, $transaction->getAmount(), $transaction->getIdempotencyKey(), $context);
	}

	#[\Override]
	public function capture(PaymentTransaction $transaction, ?Money $amount = null): array
	{
		$creds = $this->resolveCredentials($transaction->getSiteId());
		$ref = $transaction->getGatewayReference();
		if (null === $creds || null === $ref || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $ref)) {
			return ['status' => 'failed', 'reference' => $ref, 'message' => 'Missing Square credentials or invalid paymentId.'];
		}

		return $this->adapter->capture($creds, $ref, $amount, $transaction->getIdempotencyKey().':capture');
	}

	#[\Override]
	public function void(PaymentTransaction $transaction): array
	{
		$creds = $this->resolveCredentials($transaction->getSiteId());
		$ref = $transaction->getGatewayReference();
		if (null === $creds || null === $ref || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $ref)) {
			return ['status' => 'failed', 'reference' => $ref, 'message' => 'Missing Square credentials or invalid paymentId.'];
		}

		return $this->adapter->void($creds, $ref);
	}

	#[\Override]
	public function refund(PaymentTransaction $transaction, Money $amount, string $idempotencyKey, ?string $reason = null): array
	{
		$creds = $this->resolveCredentials($transaction->getSiteId());
		$ref = $transaction->getGatewayReference();
		if (null === $creds || null === $ref || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $ref)) {
			return ['status' => 'failed', 'reference' => $ref, 'message' => 'Missing Square credentials or invalid paymentId.'];
		}

		return $this->adapter->refund($creds, $ref, $amount, $idempotencyKey, $reason);
	}

	#[\Override]
	public function chargeOffSession(
		int $siteId,
		#[\SensitiveParameter]
		string $paymentMethodTokenRef,
		Money $amount,
		string $idempotencyKey,
		#[\SensitiveParameter]
		?string $externalCustomerId = null,
	): array {
		$creds = $this->resolveCredentials($siteId);
		if (null === $creds) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Square credentials are not configured.'];
		}

		return $this->adapter->chargeCardOnFile($creds, $paymentMethodTokenRef, $amount, $idempotencyKey, $externalCustomerId);
	}

	/**
	 * @param array<string, mixed> $context
	 *
	 * @return array<string, mixed>|null
	 */
	private function resolveCredentials(int $siteId, array $context = []): ?array
	{
		$creds = is_array($context['credentials'] ?? null) ?
			$context['credentials'] :
			$this->credentialResolver->resolveApiCredentials($siteId, 'square');

		if (!is_string($creds['access_token'] ?? null) || '' === $creds['access_token']) {
			return null;
		}

		return $creds;
	}
}
