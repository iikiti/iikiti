<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Optional SPI for gateways supporting PCI SAQ-A hosted payment-method update sessions.
 */
#[AutoconfigureTag('iikiti.ecommerce.payment_method_updater')]
interface PaymentMethodUpdaterInterface
{
	public function getCode(): string;

	public function supportsHostedUpdateSession(): bool;

	/**
	 * Creates a hosted gateway session allowing the customer to replace their saved payment method.
	 * Implementations may lazily create/derive a gateway customer ID and return it via `externalCustomerId`
	 * even if subsequent session creation fails, so callers can persist it and avoid orphaned customers.
	 *
	 * @return array{redirectUrl: string|null, sessionId: string|null, error: string|null, externalCustomerId?: string|null, merchantReference?: string|null}
	 */
	public function createUpdateSession(
		int $siteId,
		int $userId,
		?string $externalSubscriptionId,
		string $returnUrl,
		string $cancelUrl,
		#[\SensitiveParameter]
		?string $externalCustomerId = null,
		?string $currencyCode = null,
	): array;

	/**
	 * Verifies a completed hosted session server-side and returns the new gateway token reference.
	 * Callers must NEVER accept a raw client-supplied paymentMethodTokenRef.
	 *
	 * @return array{status: string, paymentMethodTokenRef: string|null, error: string|null, externalCustomerId?: string|null}
	 */
	public function confirmUpdateSession(
		int $siteId,
		int $userId,
		string $sessionId,
		#[\SensitiveParameter]
		?string $expectedCustomerId = null,
		#[\SensitiveParameter]
		?string $sessionResult = null,
	): array;
}
