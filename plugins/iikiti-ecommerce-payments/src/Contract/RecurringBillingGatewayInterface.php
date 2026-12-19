<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.recurring_gateway')]
interface RecurringBillingGatewayInterface
{
	public const AUTHORITY_APP_DRIVEN = 'app_driven';
	public const AUTHORITY_GATEWAY_MANAGED = 'gateway_managed';

	public function getCode(): string;

	/**
	 * Declares whether the application scheduler drives renewals ('app_driven')
	 * or the gateway manages recurring billing natively ('gateway_managed').
	 */
	public function getBillingAuthority(): string;

	/**
	 * Charge a saved payment method off-session using a deterministic persisted idempotency key.
	 *
	 * @return array{status: string, reference: string|null, message: string|null, declineType?: string|null, declineCode?: string|null}
	 */
	public function chargeOffSession(
		int $siteId,
		#[\SensitiveParameter]
		string $paymentMethodTokenRef,
		Money $amount,
		string $idempotencyKey,
		#[\SensitiveParameter]
		?string $externalCustomerId = null,
	): array;
}
