<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Optional SPI for gateways (e.g., Square) that tokenize card updates inside a
 * client-side PCI SAQ-A iframe and exchange a single-use nonce server-side.
 */
#[AutoconfigureTag('iikiti.ecommerce.nonce_card_updater')]
interface NonceCardUpdaterInterface
{
	public function getCode(): string;

	/**
	 * Returns strictly public client-side SDK configuration (never secret API keys or access tokens).
	 *
	 * @return array{environment: string, applicationId: string, locationId: string}|null
	 */
	public function getClientConfig(int $siteId): ?array;

	/**
	 * Saves a new card-on-file from a single-use client tokenization nonce.
	 * Implementations may lazily create a gateway customer ID and return it via `externalCustomerId`
	 * even if card creation subsequently fails, so callers can persist it.
	 *
	 * @return array{status: string, paymentMethodTokenRef: string|null, error: string|null, externalCustomerId?: string|null}
	 */
	public function saveCardFromNonce(
		int $siteId,
		int $userId,
		#[\SensitiveParameter]
		string $nonce,
		#[\SensitiveParameter]
		?string $externalCustomerId,
		string $idempotencyKey,
	): array;
}
