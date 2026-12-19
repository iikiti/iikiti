<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Server-driven POS terminal driver contract (Stripe Terminal, Square Terminal, Cash).
 */
#[AutoconfigureTag('iikiti.ecommerce.pos_terminal_driver')]
interface PosTerminalDriverInterface
{
	public function getCode(): string;

	/**
	 * @return list<array{externalId: string, label: string, status: string, deviceType?: string}>
	 */
	public function listReaders(int $siteId, ?string $locationFilter = null): array;

	/**
	 * @param array<string, mixed> $metadata
	 */
	public function initiatePayment(
		int $siteId,
		string $externalTerminalId,
		Money $amount,
		string $idempotencyKey,
		array $metadata = [],
	): PosTerminalPaymentResult;

	public function getPaymentStatus(int $siteId, string $externalCheckoutId): PosTerminalPaymentStatus;

	public function cancelPayment(int $siteId, string $externalTerminalId, string $externalCheckoutId): void;
}
