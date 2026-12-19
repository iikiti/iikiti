<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAdyen\Gateway;

use iikiti\Extension\EcommerceCore\Money\Money;

interface AdyenSdkAdapterInterface
{
	/**
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $context
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function authorize(array $credentials, Money $amount, string $idempotencyKey, array $context = []): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function capture(array $credentials, string $pspReference, Money $amount, string $idempotencyKey): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function void(array $credentials, string $pspReference, string $idempotencyKey): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function refund(array $credentials, string $pspReference, Money $amount, string $idempotencyKey): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null, declineType?: string|null, declineCode?: string|null}
	 */
	public function chargeStoredMethod(
		array $credentials,
		#[\SensitiveParameter]
		string $storedPaymentMethodId,
		Money $amount,
		string $idempotencyKey,
		#[\SensitiveParameter]
		?string $shopperReference = null,
	): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{redirectUrl: string|null, sessionId: string|null, externalCustomerId?: string|null, merchantReference?: string|null, error: string|null}
	 */
	public function createUpdateSession(
		array $credentials,
		string $shopperReference,
		string $currencyCode,
		string $returnUrl,
		string $idempotencyKey,
	): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, paymentMethodTokenRef: string|null, externalCustomerId?: string|null, error: string|null}
	 */
	public function getSessionResult(
		array $credentials,
		string $sessionId,
		string $expectedShopperReference,
		#[\SensitiveParameter]
		?string $sessionResult = null,
	): array;
}
