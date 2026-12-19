<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Pos;

use iikiti\Extension\EcommerceCore\Contract\PosTerminalDriverInterface;
use iikiti\Extension\EcommerceCore\Contract\PosTerminalPaymentResult;
use iikiti\Extension\EcommerceCore\Contract\PosTerminalPaymentStatus;
use iikiti\Extension\EcommerceCore\Money\Money;

/**
 * In-store cash tender driver for tablet POS checkout.
 */
final class CashPosTerminalDriver implements PosTerminalDriverInterface
{
	#[\Override]
	public function getCode(): string
	{
		return 'cash';
	}

	#[\Override]
	public function listReaders(int $siteId, ?string $locationFilter = null): array
	{
		return [
			[
				'externalId' => 'cash_drawer',
				'label' => 'Cash Drawer',
				'status' => 'online',
				'deviceType' => 'cash',
			],
		];
	}

	#[\Override]
	public function initiatePayment(
		int $siteId,
		string $externalTerminalId,
		Money $amount,
		string $idempotencyKey,
		array $metadata = [],
	): PosTerminalPaymentResult {
		$tendered = isset($metadata['cash_tendered_minor']) && is_int($metadata['cash_tendered_minor']) ?
			$metadata['cash_tendered_minor'] :
			$amount->amountMinor;

		if ($tendered < $amount->amountMinor) {
			return new PosTerminalPaymentResult(
				state: 'failed',
				failureReason: 'Cash tendered is less than the amount due.',
			);
		}

		return new PosTerminalPaymentResult(
			state: 'succeeded',
			externalCheckoutId: 'cash_'.substr(hash('sha256', $idempotencyKey), 0, 24),
			cashChangeMinor: $tendered - $amount->amountMinor,
		);
	}

	#[\Override]
	public function getPaymentStatus(int $siteId, string $externalCheckoutId): PosTerminalPaymentStatus
	{
		return new PosTerminalPaymentStatus(
			state: 'succeeded',
			externalCheckoutId: $externalCheckoutId,
		);
	}

	#[\Override]
	public function cancelPayment(int $siteId, string $externalTerminalId, string $externalCheckoutId): void
	{
		// Cash tenders settle synchronously and are refunded rather than cancelled mid-flight.
	}
}
