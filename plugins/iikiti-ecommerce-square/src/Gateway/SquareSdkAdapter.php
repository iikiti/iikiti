<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Gateway;

use iikiti\Extension\EcommerceCore\Money\Money;
use Square\Environments;
use Square\Payments\Requests\CancelPaymentsRequest;
use Square\Payments\Requests\CompletePaymentRequest;
use Square\Payments\Requests\CreatePaymentRequest;
use Square\Refunds\Requests\RefundPaymentRequest;
use Square\SquareClient;
use Square\Types\Currency as SquareCurrency;
use Square\Types\Money as SquareMoney;

final class SquareSdkAdapter implements SquareSdkAdapterInterface
{
	#[\Override]
	public function authorize(array $credentials, Money $amount, string $idempotencyKey, array $context = []): array
	{
		try {
			$client = $this->buildClient($credentials);
			$sourceId = is_string($context['source_id'] ?? null) ? $context['source_id'] : '';
			$res = $client->payments->create(new CreatePaymentRequest([
				'sourceId' => $sourceId,
				'idempotencyKey' => substr($idempotencyKey, 0, 45),
				'autocomplete' => false,
				'amountMoney' => new SquareMoney(['amount' => $amount->amountMinor, 'currency' => (SquareCurrency::tryFrom($amount->currencyCode) ?? SquareCurrency::Usd)->value]),
			]));
			$payment = $res->getPayment();
			$id = null !== $payment ? $payment->getId() : null;

			return [
				'status' => is_string($id) ? 'authorized' : 'failed',
				'reference' => is_string($id) ? $id : null,
				'message' => is_string($id) ? null : 'Square authorize failed.',
			];
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Square authorize error: '.$e->getMessage()];
		}
	}

	#[\Override]
	public function capture(array $credentials, string $paymentId, ?Money $amount, string $idempotencyKey): array
	{
		try {
			$client = $this->buildClient($credentials);
			$res = $client->payments->complete(new CompletePaymentRequest(['paymentId' => $paymentId]));
			$payment = $res->getPayment();

			return [
				'status' => null !== $payment ? 'captured' : 'failed',
				'reference' => null !== $payment ? ($payment->getId() ?? $paymentId) : $paymentId,
				'message' => null !== $payment ? null : 'Square capture failed.',
			];
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => $paymentId, 'message' => 'Square capture error: '.$e->getMessage()];
		}
	}

	#[\Override]
	public function void(array $credentials, string $paymentId): array
	{
		try {
			$client = $this->buildClient($credentials);
			$res = $client->payments->cancel(new CancelPaymentsRequest(['paymentId' => $paymentId]));
			$payment = $res->getPayment();

			return [
				'status' => null !== $payment ? 'voided' : 'failed',
				'reference' => null !== $payment ? ($payment->getId() ?? $paymentId) : $paymentId,
				'message' => null !== $payment ? null : 'Square void failed.',
			];
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => $paymentId, 'message' => 'Square void error: '.$e->getMessage()];
		}
	}

	#[\Override]
	public function refund(array $credentials, string $paymentId, Money $amount, string $idempotencyKey, ?string $reason = null): array
	{
		try {
			$client = $this->buildClient($credentials);
			$res = $client->refunds->refundPayment(new RefundPaymentRequest([
				'idempotencyKey' => substr($idempotencyKey, 0, 45),
				'paymentId' => $paymentId,
				'amountMoney' => new SquareMoney(['amount' => $amount->amountMinor, 'currency' => (SquareCurrency::tryFrom($amount->currencyCode) ?? SquareCurrency::Usd)->value]),
				'reason' => $reason,
			]));
			$refund = $res->getRefund();

			return [
				'status' => null !== $refund ? 'refunded' : 'failed',
				'reference' => null !== $refund ? $refund->getId() : $paymentId,
				'message' => null !== $refund ? null : 'Square refund failed.',
			];
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => $paymentId, 'message' => 'Square refund error: '.$e->getMessage()];
		}
	}

	#[\Override]
	public function chargeCardOnFile(array $credentials, #[\SensitiveParameter] string $cardId, Money $amount, string $idempotencyKey): array
	{
		try {
			$client = $this->buildClient($credentials);
			$res = $client->payments->create(new CreatePaymentRequest([
				'sourceId' => $cardId,
				'idempotencyKey' => substr($idempotencyKey, 0, 45),
				'autocomplete' => true,
				'amountMoney' => new SquareMoney(['amount' => $amount->amountMinor, 'currency' => (SquareCurrency::tryFrom($amount->currencyCode) ?? SquareCurrency::Usd)->value]),
			]));
			$payment = $res->getPayment();
			$id = null !== $payment ? $payment->getId() : null;

			return [
				'status' => is_string($id) ? 'captured' : 'failed',
				'reference' => is_string($id) ? $id : null,
				'message' => is_string($id) ? null : 'Square off-session charge failed.',
			];
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Square off-session charge error: '.$e->getMessage()];
		}
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function buildClient(array $credentials): SquareClient
	{
		$token = is_string($credentials['access_token'] ?? null) ? $credentials['access_token'] : '';
		$baseUrl = 'production' === ($credentials['environment'] ?? 'sandbox') ?
			Environments::Production->value :
			Environments::Sandbox->value;

		return new SquareClient(
			token: $token,
			options: ['baseUrl' => $baseUrl],
		);
	}
}
