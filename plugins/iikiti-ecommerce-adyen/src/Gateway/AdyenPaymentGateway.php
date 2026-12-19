<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAdyen\Gateway;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver;
use iikiti\Extension\EcommercePayments\Contract\PaymentGatewayInterface;
use iikiti\Extension\EcommercePayments\Contract\RecurringBillingGatewayInterface;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;

final readonly class AdyenPaymentGateway implements PaymentGatewayInterface, RecurringBillingGatewayInterface
{
	public function __construct(
		private GatewayCredentialResolver $credentialResolver,
		private AdyenSdkAdapterInterface $adapter,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'adyen';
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
			return ['status' => 'failed', 'reference' => null, 'message' => 'Adyen credentials are not configured.'];
		}

		return $this->adapter->authorize($creds, $transaction->getAmount(), $transaction->getIdempotencyKey(), $context);
	}

	#[\Override]
	public function capture(PaymentTransaction $transaction, ?Money $amount = null): array
	{
		$creds = $this->resolveCredentials($transaction->getSiteId());
		$ref = $transaction->getGatewayReference();
		if (null === $creds || null === $ref || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $ref)) {
			return ['status' => 'failed', 'reference' => $ref, 'message' => 'Missing Adyen credentials or invalid pspReference.'];
		}

		return $this->adapter->capture($creds, $ref, $amount ?? $transaction->getAmount(), $transaction->getIdempotencyKey().':capture');
	}

	#[\Override]
	public function void(PaymentTransaction $transaction): array
	{
		$creds = $this->resolveCredentials($transaction->getSiteId());
		$ref = $transaction->getGatewayReference();
		if (null === $creds || null === $ref || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $ref)) {
			return ['status' => 'failed', 'reference' => $ref, 'message' => 'Missing Adyen credentials or invalid pspReference.'];
		}

		return $this->adapter->void($creds, $ref, $transaction->getIdempotencyKey().':void');
	}

	#[\Override]
	public function refund(PaymentTransaction $transaction, Money $amount, string $idempotencyKey, ?string $reason = null): array
	{
		$creds = $this->resolveCredentials($transaction->getSiteId());
		$ref = $transaction->getGatewayReference();
		if (null === $creds || null === $ref || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $ref)) {
			return ['status' => 'failed', 'reference' => $ref, 'message' => 'Missing Adyen credentials or invalid pspReference.'];
		}

		return $this->adapter->refund($creds, $ref, $amount, $idempotencyKey);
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
			return ['status' => 'failed', 'reference' => null, 'message' => 'Adyen credentials are not configured.'];
		}

		return $this->adapter->chargeStoredMethod($creds, $paymentMethodTokenRef, $amount, $idempotencyKey, $externalCustomerId);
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
			$this->credentialResolver->resolveApiCredentials($siteId, 'adyen');

		if (!is_string($creds['api_key'] ?? null) || '' === $creds['api_key'] || !is_string($creds['merchant_account'] ?? null) || '' === $creds['merchant_account']) {
			return null;
		}

		return $creds;
	}
}
