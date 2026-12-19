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
				'idempotencyKey' => self::normalizeIdempotencyKey($idempotencyKey),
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
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Square payment authorization error.'];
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
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $paymentId, 'message' => 'Square payment capture error.'];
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
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $paymentId, 'message' => 'Square payment void error.'];
		}
	}

	#[\Override]
	public function refund(array $credentials, string $paymentId, Money $amount, string $idempotencyKey, ?string $reason = null): array
	{
		try {
			$client = $this->buildClient($credentials);
			$res = $client->refunds->refundPayment(new RefundPaymentRequest([
				'idempotencyKey' => self::normalizeIdempotencyKey($idempotencyKey),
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
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $paymentId, 'message' => 'Square refund error.'];
		}
	}

	#[\Override]
	public function chargeCardOnFile(
		array $credentials,
		#[\SensitiveParameter]
		string $cardId,
		Money $amount,
		string $idempotencyKey,
		#[\SensitiveParameter]
		?string $customerId = null,
	): array {
		try {
			$client = $this->buildClient($credentials);
			$payload = [
				'sourceId' => $cardId,
				'idempotencyKey' => self::normalizeIdempotencyKey($idempotencyKey),
				'autocomplete' => true,
				'amountMoney' => new SquareMoney(['amount' => $amount->amountMinor, 'currency' => (SquareCurrency::tryFrom($amount->currencyCode) ?? SquareCurrency::Usd)->value]),
			];
			if (null !== $customerId && '' !== trim($customerId)) {
				$payload['customerId'] = trim($customerId);
			}
			$res = $client->payments->create(new CreatePaymentRequest($payload));
			$payment = $res->getPayment();
			$id = null !== $payment ? $payment->getId() : null;
			$declineCode = null;
			if (!is_string($id) && method_exists($res, 'getErrors') && is_array($res->getErrors())) {
				$declineCode = self::extractFirstErrorCode($res->getErrors());
			}

			return [
				'status' => is_string($id) ? 'captured' : 'failed',
				'reference' => is_string($id) ? $id : null,
				'message' => is_string($id) ? null : 'Square off-session charge failed.',
				'declineCode' => $declineCode,
				'declineType' => null,
			];
		} catch (\Throwable $e) {
			// Square SDK throws API exceptions on 4xx declines; extract structured error code safely without leaking raw exception text.
			$declineCode = method_exists($e, 'getErrors') && is_array($e->getErrors()) ?
				self::extractFirstErrorCode($e->getErrors()) :
				null;

			return [
				'status' => 'failed',
				'reference' => null,
				'message' => 'Square off-session charge failed.',
				'declineCode' => $declineCode,
				'declineType' => null,
			];
		}
	}

	#[\Override]
	public function createCustomer(
		array $credentials,
		int $siteId,
		int $userId,
		string $idempotencyKey,
	): array {
		try {
			$client = $this->buildClient($credentials);
			$res = $client->customers->create(new \Square\Customers\Requests\CreateCustomerRequest([
				'idempotencyKey' => self::normalizeIdempotencyKey($idempotencyKey),
				'referenceId' => sprintf('site:%d:user:%d', $siteId, $userId),
			]));
			$customer = $res->getCustomer();
			$id = null !== $customer ? $customer->getId() : null;

			return [
				'status' => is_string($id) && '' !== $id ? 'created' : 'failed',
				'customerId' => is_string($id) && '' !== $id ? $id : null,
				'error' => is_string($id) && '' !== $id ? null : 'Square customer creation failed.',
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'customerId' => null, 'error' => 'Square customer creation error.'];
		}
	}

	#[\Override]
	public function createCardFromNonce(
		array $credentials,
		#[\SensitiveParameter]
		string $nonce,
		string $customerId,
		string $idempotencyKey,
	): array {
		try {
			$client = $this->buildClient($credentials);
			$res = $client->cards->create(new \Square\Cards\Requests\CreateCardRequest([
				'idempotencyKey' => self::normalizeIdempotencyKey($idempotencyKey),
				'sourceId' => $nonce,
				'card' => new \Square\Types\Card(['customerId' => $customerId]),
			]));
			$card = $res->getCard();
			$cardId = null !== $card ? $card->getId() : null;
			$cardCustomerId = null !== $card ? $card->getCustomerId() : null;

			return [
				'status' => is_string($cardId) && '' !== $cardId ? 'created' : 'failed',
				'cardId' => is_string($cardId) && '' !== $cardId ? $cardId : null,
				'customerId' => is_string($cardCustomerId) && '' !== $cardCustomerId ? $cardCustomerId : null,
				'error' => is_string($cardId) && '' !== $cardId ? null : 'Square card creation failed.',
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'cardId' => null, 'customerId' => null, 'error' => 'Square card creation error.'];
		}
	}

	#[\Override]
	public function listTerminalDevices(array $credentials, ?string $locationFilter = null): array
	{
		try {
			$client = $this->buildClient($credentials);
			if (!isset($client->devices) || !method_exists($client->devices, 'list')) {
				return [];
			}
			$response = $client->devices->list();
			$out = [];
			foreach ($response as $device) {
				$id = is_object($device) && method_exists($device, 'getId') ? $device->getId() : null;
				if (!is_string($id) || '' === $id) {
					continue;
				}
				$attrs = is_object($device) && method_exists($device, 'getAttributes') ? $device->getAttributes() : null;
				$name = is_object($attrs) && method_exists($attrs, 'getName') ? $attrs->getName() : null;
				$type = is_object($attrs) && method_exists($attrs, 'getType') ? $attrs->getType() : null;
				$statusObj = is_object($device) && method_exists($device, 'getStatus') ? $device->getStatus() : null;
				$category = is_object($statusObj) && method_exists($statusObj, 'getCategory') ? $statusObj->getCategory() : 'unknown';

				$out[] = [
					'externalId' => $id,
					'label' => is_string($name) && '' !== trim($name) ? trim($name) : $id,
					'status' => is_string($category) ? strtolower($category) : 'unknown',
					'deviceType' => is_string($type) ? $type : 'terminal',
				];
			}

			return $out;
		} catch (\Throwable) {
			return [];
		}
	}

	#[\Override]
	public function createTerminalCheckout(
		array $credentials,
		string $deviceId,
		Money $amount,
		string $idempotencyKey,
		?string $referenceId = null,
	): array {
		try {
			$client = $this->buildClient($credentials);
			$req = new \Square\Terminal\Checkouts\Requests\CreateTerminalCheckoutRequest([
				'idempotencyKey' => self::normalizeIdempotencyKey($idempotencyKey),
				'checkout' => new \Square\Types\TerminalCheckout([
					'amountMoney' => new SquareMoney([
						'amount' => $amount->amountMinor,
						'currency' => (SquareCurrency::tryFrom($amount->currencyCode) ?? SquareCurrency::Usd)->value,
					]),
					'deviceOptions' => new \Square\Types\DeviceCheckoutOptions(['deviceId' => $deviceId]),
					'referenceId' => $referenceId,
				]),
			]);
			$res = $client->terminal->checkouts->create($req);
			$checkout = $res->getCheckout();
			$id = null !== $checkout ? $checkout->getId() : null;
			$status = null !== $checkout ? (string) ($checkout->getStatus() ?? 'PENDING') : 'FAILED';

			return [
				'state' => self::mapSquareCheckoutState($status),
				'checkoutId' => is_string($id) ? $id : null,
				'message' => is_string($id) ? null : 'Square Terminal checkout creation failed.',
			];
		} catch (\Throwable) {
			return ['state' => 'failed', 'checkoutId' => null, 'message' => 'Square Terminal checkout error.'];
		}
	}

	#[\Override]
	public function getTerminalCheckout(array $credentials, string $checkoutId): array
	{
		try {
			$client = $this->buildClient($credentials);
			$res = $client->terminal->checkouts->get(new \Square\Terminal\Checkouts\Requests\GetCheckoutsRequest(['checkoutId' => $checkoutId]));
			$checkout = $res->getCheckout();
			$status = null !== $checkout ? (string) ($checkout->getStatus() ?? 'IN_PROGRESS') : 'FAILED';

			return [
				'state' => self::mapSquareCheckoutState($status),
				'checkoutId' => $checkoutId,
				'message' => null,
			];
		} catch (\Throwable) {
			return ['state' => 'in_progress', 'checkoutId' => $checkoutId, 'message' => null];
		}
	}

	#[\Override]
	public function cancelTerminalCheckout(array $credentials, string $checkoutId): void
	{
		try {
			$client = $this->buildClient($credentials);
			$client->terminal->checkouts->cancel(new \Square\Terminal\Checkouts\Requests\CancelCheckoutsRequest(['checkoutId' => $checkoutId]));
		} catch (\Throwable) {
			// Best-effort cancel.
		}
	}

	private static function mapSquareCheckoutState(string $status): string
	{
		return match (strtoupper($status)) {
			'COMPLETED' => 'succeeded',
			'CANCELED', 'CANCEL_REQUESTED' => 'cancelled',
			'FAILED' => 'failed',
			'IN_PROGRESS' => 'in_progress',
			default => 'pending',
		};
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
			options: [
				'baseUrl' => $baseUrl,
				'timeout' => 15.0,
				'maxRetries' => 0,
			],
		);
	}

	private static function normalizeIdempotencyKey(string $key): string
	{
		return strlen($key) <= 45 ? $key : 'sq_'.substr(hash('sha256', $key), 0, 40);
	}

	/**
	 * @param array<int|string, mixed> $errors
	 */
	private static function extractFirstErrorCode(array $errors): ?string
	{
		$firstErr = $errors[0] ?? null;
		if (is_object($firstErr) && method_exists($firstErr, 'getCode') && is_string($firstErr->getCode()) && '' !== $firstErr->getCode()) {
			return $firstErr->getCode();
		}
		if (is_array($firstErr) && is_string($firstErr['code'] ?? null) && '' !== $firstErr['code']) {
			return $firstErr['code'];
		}

		return null;
	}
}
