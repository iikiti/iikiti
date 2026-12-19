<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Terminal;

use iikiti\Extension\EcommerceCore\Contract\PosTerminalDriverInterface;
use iikiti\Extension\EcommerceCore\Contract\PosTerminalPaymentResult;
use iikiti\Extension\EcommerceCore\Contract\PosTerminalPaymentStatus;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver;
use iikiti\Extension\EcommerceSquare\Gateway\SquareSdkAdapterInterface;

/**
 * Server-driven Square Terminal API driver for tablet POS checkout.
 */
final readonly class SquareTerminalDriver implements PosTerminalDriverInterface
{
	public function __construct(
		private SquareSdkAdapterInterface $sdk,
		private GatewayCredentialResolver $credentials,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'square_terminal';
	}

	#[\Override]
	public function listReaders(int $siteId, ?string $locationFilter = null): array
	{
		$creds = $this->credentials->resolveApiCredentials($siteId, 'square');
		if ([] === $creds) {
			return [];
		}

		return $this->sdk->listTerminalDevices($creds, $locationFilter);
	}

	#[\Override]
	public function initiatePayment(
		int $siteId,
		string $externalTerminalId,
		Money $amount,
		string $idempotencyKey,
		array $metadata = [],
	): PosTerminalPaymentResult {
		$creds = $this->credentials->resolveApiCredentials($siteId, 'square');
		if ([] === $creds) {
			return new PosTerminalPaymentResult(state: 'failed', failureReason: 'Square credentials are not configured for this site.');
		}

		$referenceId = isset($metadata['order_number']) && is_string($metadata['order_number']) ? $metadata['order_number'] : null;
		$result = $this->sdk->createTerminalCheckout($creds, $externalTerminalId, $amount, $idempotencyKey, $referenceId);

		return new PosTerminalPaymentResult(
			state: $result['state'],
			externalCheckoutId: $result['checkoutId'],
			failureReason: $result['message'],
		);
	}

	#[\Override]
	public function getPaymentStatus(int $siteId, string $externalCheckoutId): PosTerminalPaymentStatus
	{
		$creds = $this->credentials->resolveApiCredentials($siteId, 'square');
		if ([] === $creds) {
			return new PosTerminalPaymentStatus(state: 'failed', externalCheckoutId: $externalCheckoutId, failureReason: 'Square credentials missing.');
		}

		$result = $this->sdk->getTerminalCheckout($creds, $externalCheckoutId);

		return new PosTerminalPaymentStatus(
			state: $result['state'],
			externalCheckoutId: $result['checkoutId'],
			failureReason: $result['message'],
		);
	}

	#[\Override]
	public function cancelPayment(int $siteId, string $externalTerminalId, string $externalCheckoutId): void
	{
		$creds = $this->credentials->resolveApiCredentials($siteId, 'square');
		if ([] === $creds) {
			return;
		}

		$this->sdk->cancelTerminalCheckout($creds, $externalCheckoutId);
	}
}
