<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.payment_gateway')]
interface PaymentGatewayInterface
{
	public function getCode(): string;

	public function supportsRefunds(): bool;

	/**
	 * @param array<string, mixed> $context
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function authorize(PaymentTransaction $transaction, array $context = []): array;

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function capture(PaymentTransaction $transaction, ?Money $amount = null): array;

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function void(PaymentTransaction $transaction): array;

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	public function refund(PaymentTransaction $transaction, Money $amount, string $idempotencyKey, ?string $reason = null): array;
}
