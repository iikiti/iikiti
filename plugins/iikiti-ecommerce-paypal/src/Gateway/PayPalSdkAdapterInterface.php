<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Gateway;

use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * Thin testable adapter wrapping paypal/paypal-server-sdk calls.
 */
interface PayPalSdkAdapterInterface
{
	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function authorize(array $credentials, Money $amount, string $idempotencyKey): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function capture(array $credentials, string $authorizationId, ?Money $amount, string $idempotencyKey): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function void(array $credentials, string $authorizationId, string $idempotencyKey): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function refund(array $credentials, string $captureId, Money $amount, string $idempotencyKey, ?string $reason = null): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function chargeVaultToken(array $credentials, #[\SensitiveParameter] string $vaultId, Money $amount, string $idempotencyKey): array;
}
