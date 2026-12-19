<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Gateway;

use iikiti\Extension\EcommerceCore\Money\Money;

interface SquareSdkAdapterInterface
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
	public function capture(array $credentials, string $paymentId, ?Money $amount, string $idempotencyKey): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function void(array $credentials, string $paymentId): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function refund(array $credentials, string $paymentId, Money $amount, string $idempotencyKey, ?string $reason = null): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, reference: string|null, message: string|null, declineType?: string|null, declineCode?: string|null}
	 */
	public function chargeCardOnFile(
		array $credentials,
		#[\SensitiveParameter]
		string $cardId,
		Money $amount,
		string $idempotencyKey,
		#[\SensitiveParameter]
		?string $customerId = null,
	): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, customerId: string|null, error: string|null}
	 */
	public function createCustomer(
		array $credentials,
		int $siteId,
		int $userId,
		string $idempotencyKey,
	): array;

	/**
	 * @param array<string, mixed> $credentials
	 *
	 * @return array{status: string, cardId: string|null, customerId: string|null, error: string|null}
	 */
	public function createCardFromNonce(
		array $credentials,
		#[\SensitiveParameter]
		string $nonce,
		string $customerId,
		string $idempotencyKey,
	): array;
}
