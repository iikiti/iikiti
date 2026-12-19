<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Optional SPI implemented by payment gateways that support non-cart, single-charge
 * direct payment sessions (e.g. Stripe PaymentIntent client_secret, Manual, Sandbox).
 */
#[AutoconfigureTag('iikiti.ecommerce.direct_payment_session')]
interface DirectPaymentSessionInterface
{
	public function getCode(): string;

	/**
	 * Initializes a payment session for the given transaction.
	 *
	 * @param array<string, mixed> $context
	 */
	public function createSession(PaymentTransaction $transaction, array $context = []): DirectPaymentSessionResult;

	/**
	 * Server-side confirmation/verification of the payment session.
	 * Implementations MUST verify status, amount, and currency with the gateway
	 * and MUST NOT trust client-supplied status values.
	 *
	 * @param array<string, mixed> $context
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function confirmSession(PaymentTransaction $transaction, array $context = []): array;
}
