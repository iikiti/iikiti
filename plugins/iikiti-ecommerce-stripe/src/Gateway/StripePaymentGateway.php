<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceStripe\Gateway;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Contract\PaymentGatewayInterface;
use iikiti\Extension\EcommercePayments\Contract\RecurringBillingGatewayInterface;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use iikiti\Extension\EcommerceStripe\Config\StripeCredentialResolver;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class StripePaymentGateway implements PaymentGatewayInterface, RecurringBillingGatewayInterface
{
	private const API_BASE = 'https://api.stripe.com/v1';
	private const ALLOWED_REFUND_REASONS = ['duplicate', 'fraudulent', 'requested_by_customer'];

	public function __construct(
		private readonly HttpClientInterface $httpClient,
		private readonly ?StripeCredentialResolver $credentialResolver = null,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'stripe';
	}

	#[\Override]
	public function supportsRefunds(): bool
	{
		return true;
	}

	#[\Override]
	public function getBillingAuthority(): string
	{
		return self::AUTHORITY_APP_DRIVEN;
	}

	/**
	 * @param array<string, mixed> $context
	 *
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	#[\Override]
	public function authorize(PaymentTransaction $transaction, array $context = []): array
	{
		$secretKey = is_string($context['secret_key'] ?? null) && '' !== trim($context['secret_key']) ?
			trim($context['secret_key']) :
			($this->credentialResolver?->resolveSecretKey($transaction->getSiteId()) ?? '');
		if ('' === $secretKey) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Stripe secret key is not configured.'];
		}

		$amount = $transaction->getAmount();
		$result = $this->post('/payment_intents', $secretKey, [
			'amount' => $amount->amountMinor,
			'currency' => strtolower($amount->currencyCode),
			'capture_method' => 'manual',
		], $transaction->getIdempotencyKey());

		if (!$result['ok'] || !is_string($result['body']['id'] ?? null) || '' === $result['body']['id']) {
			return ['status' => 'failed', 'reference' => null, 'message' => $result['error'] ?? 'Stripe authorization failed.'];
		}

		return [
			'status' => 'authorized',
			'reference' => $result['body']['id'],
			'message' => null,
		];
	}

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	#[\Override]
	public function capture(PaymentTransaction $transaction, ?Money $amount = null): array
	{
		$ref = $this->validatedReference($transaction->getGatewayReference());
		if (null === $ref) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Missing or invalid Stripe PaymentIntent reference.'];
		}

		$secretKey = $this->credentialResolver?->resolveSecretKey($transaction->getSiteId()) ?? '';
		if ('' === $secretKey) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Stripe secret key is not configured.'];
		}

		$body = [];
		if (null !== $amount) {
			$body['amount_to_capture'] = $amount->amountMinor;
		}

		$result = $this->post(
			'/payment_intents/'.$ref.'/capture',
			$secretKey,
			$body,
			$transaction->getIdempotencyKey().':capture',
		);

		if (
			!$result['ok'] ||
			'succeeded' !== ($result['body']['status'] ?? null) ||
			!is_string($result['body']['id'] ?? null)
		) {
			return ['status' => 'failed', 'reference' => null, 'message' => $result['error'] ?? 'Stripe capture failed.'];
		}

		return ['status' => 'captured', 'reference' => $result['body']['id'], 'message' => null];
	}

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	#[\Override]
	public function void(PaymentTransaction $transaction): array
	{
		$ref = $this->validatedReference($transaction->getGatewayReference());
		if (null === $ref) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Missing or invalid Stripe PaymentIntent reference.'];
		}

		$secretKey = $this->credentialResolver?->resolveSecretKey($transaction->getSiteId()) ?? '';
		if ('' === $secretKey) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Stripe secret key is not configured.'];
		}

		$result = $this->post(
			'/payment_intents/'.$ref.'/cancel',
			$secretKey,
			[],
			$transaction->getIdempotencyKey().':void',
		);

		if (
			!$result['ok'] ||
			'canceled' !== ($result['body']['status'] ?? null) ||
			!is_string($result['body']['id'] ?? null)
		) {
			return ['status' => 'failed', 'reference' => null, 'message' => $result['error'] ?? 'Stripe void failed.'];
		}

		return ['status' => 'voided', 'reference' => $result['body']['id'], 'message' => null];
	}

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	#[\Override]
	public function refund(PaymentTransaction $transaction, Money $amount, string $idempotencyKey, ?string $reason = null): array
	{
		$ref = $this->validatedReference($transaction->getGatewayReference());
		if (null === $ref) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Missing or invalid Stripe PaymentIntent reference.'];
		}

		$secretKey = $this->credentialResolver?->resolveSecretKey($transaction->getSiteId()) ?? '';
		if ('' === $secretKey) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Stripe secret key is not configured.'];
		}

		$body = [
			'payment_intent' => $ref,
			'amount' => $amount->amountMinor,
		];
		if (null !== $reason && in_array($reason, self::ALLOWED_REFUND_REASONS, true)) {
			$body['reason'] = $reason;
		}

		$result = $this->post('/refunds', $secretKey, $body, $idempotencyKey);

		if (
			!$result['ok'] ||
			!is_string($result['body']['id'] ?? null) ||
			!in_array($result['body']['status'] ?? null, ['succeeded', 'pending'], true)
		) {
			return ['status' => 'failed', 'reference' => null, 'message' => $result['error'] ?? 'Stripe refund failed.'];
		}

		return ['status' => 'refunded', 'reference' => $result['body']['id'], 'message' => null];
	}

	/**
	 * Charges a saved payment method off-session via Stripe PaymentIntents.
	 *
	 * @return array{status: string, reference: string|null, message: string|null, declineType?: string|null, declineCode?: string|null}
	 */
	#[\Override]
	public function chargeOffSession(
		int $siteId,
		#[\SensitiveParameter]
		string $paymentMethodTokenRef,
		Money $amount,
		string $idempotencyKey,
		#[\SensitiveParameter]
		?string $externalCustomerId = null,
	): array {
		$tokenRef = trim($paymentMethodTokenRef);
		if ('' === $tokenRef) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Missing Stripe payment method reference.', 'declineCode' => 'missing_payment_method'];
		}

		$secretKey = $this->credentialResolver?->resolveSecretKey($siteId) ?? '';
		if ('' === $secretKey) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Stripe secret key is not configured.'];
		}

		$body = [
			'amount' => $amount->amountMinor,
			'currency' => strtolower($amount->currencyCode),
			'payment_method' => $tokenRef,
			'confirm' => 'true',
			'off_session' => 'true',
		];
		$customerId = null !== $externalCustomerId ? trim($externalCustomerId) : '';
		if ('' !== $customerId) {
			$body['customer'] = $customerId;
		}

		$result = $this->post('/payment_intents', $secretKey, $body, $idempotencyKey);

		if (
			!$result['ok'] ||
			'succeeded' !== ($result['body']['status'] ?? null) ||
			!is_string($result['body']['id'] ?? null)
		) {
			$errObj = is_array($result['body']['error'] ?? null) ? $result['body']['error'] : [];
			$declineCode = is_string($errObj['decline_code'] ?? null) && '' !== $errObj['decline_code'] ?
				$errObj['decline_code'] :
				(is_string($errObj['code'] ?? null) && '' !== $errObj['code'] ? $errObj['code'] : null);

			return [
				'status' => 'failed',
				'reference' => null,
				'message' => $result['error'] ?? 'Stripe off-session charge failed.',
				'declineCode' => $declineCode,
				'declineType' => null,
			];
		}

		return ['status' => 'captured', 'reference' => $result['body']['id'], 'message' => null];
	}

	private function validatedReference(?string $reference): ?string
	{
		if (null === $reference || 1 !== preg_match('/^[A-Za-z0-9_]+$/', $reference)) {
			return null;
		}

		return $reference;
	}

	/**
	 * @param array<string, scalar|list<string>> $body
	 *
	 * @return array{ok: bool, body: array<string, mixed>, error: string|null}
	 */
	private function post(string $path, #[\SensitiveParameter] string $secretKey, array $body, string $idempotencyKey): array
	{
		$url = self::API_BASE.$path;
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false);
		if (null === $parsed) {
			return ['ok' => false, 'body' => [], 'error' => 'Invalid Stripe API URL.'];
		}

		try {
			$response = $this->httpClient->request('POST', $url, [
				'headers' => [
					'Authorization' => 'Bearer '.$secretKey,
					'Idempotency-Key' => $idempotencyKey,
				],
				'body' => $body,
				'max_redirects' => 0,
				'timeout' => 15.0,
			]);

			$statusCode = $response->getStatusCode();
			$decoded = json_decode($response->getContent(false), true);
			$payload = is_array($decoded) ? $decoded : [];
			$error = is_string($payload['error']['message'] ?? null) ? $payload['error']['message'] : null;

			return [
				'ok' => $statusCode >= 200 && $statusCode < 300,
				'body' => $payload,
				'error' => $error ?? ($statusCode >= 400 ? sprintf('Stripe returned HTTP %d.', $statusCode) : null),
			];
		} catch (\Throwable) {
			return ['ok' => false, 'body' => [], 'error' => 'Stripe API communication error.'];
		}
	}
}
