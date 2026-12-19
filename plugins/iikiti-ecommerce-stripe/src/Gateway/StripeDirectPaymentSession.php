<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceStripe\Gateway;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommercePayments\Contract\DirectPaymentSessionInterface;
use iikiti\Extension\EcommercePayments\Contract\DirectPaymentSessionResult;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use iikiti\Extension\EcommerceStripe\Config\StripeCredentialResolver;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Stripe PaymentIntent direct session driver for non-cart charges (forms, donations, fees, deposits).
 */
final class StripeDirectPaymentSession implements DirectPaymentSessionInterface
{
	private const string API_BASE = 'https://api.stripe.com/v1';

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
	public function createSession(PaymentTransaction $transaction, array $context = []): DirectPaymentSessionResult
	{
		$secretKey = is_string($context['secret_key'] ?? null) && '' !== trim($context['secret_key']) ?
			trim($context['secret_key']) :
			($this->credentialResolver?->resolveSecretKey($transaction->getSiteId()) ?? '');
		if ('' === $secretKey) {
			return new DirectPaymentSessionResult(
				mode: DirectPaymentSessionResult::MODE_CLIENT_SECRET,
				status: 'failed',
				message: 'Stripe secret key is not configured.',
			);
		}

		$publishableKey = is_string($context['publishable_key'] ?? null) && '' !== trim($context['publishable_key']) ?
			trim($context['publishable_key']) :
			$this->credentialResolver?->resolvePublishableKey($transaction->getSiteId());

		$captureMode = ($context['capture_mode'] ?? 'automatic') === 'manual' ? 'manual' : 'automatic';
		$amount = $transaction->getAmount();

		$url = self::API_BASE.'/payment_intents';
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'])) {
			return new DirectPaymentSessionResult(
				mode: DirectPaymentSessionResult::MODE_CLIENT_SECRET,
				status: 'failed',
				message: 'Invalid Stripe endpoint URL.',
			);
		}

		try {
			$response = $this->httpClient->request('POST', $url, [
				'auth_bearer' => $secretKey,
				'max_redirects' => 0,
				'timeout' => 10,
				'headers' => ['Idempotency-Key' => $transaction->getIdempotencyKey()],
				'body' => [
					'amount' => $amount->amountMinor,
					'currency' => strtolower($amount->currencyCode),
					'capture_method' => $captureMode,
					'automatic_payment_methods' => ['enabled' => 'true'],
					'metadata' => [
						'source_type' => $transaction->getSourceType(),
						'source_reference' => $transaction->getSourceReference() ?? '',
					],
				],
			]);
			$statusCode = $response->getStatusCode();
			$data = $response->toArray(false);
		} catch (\Throwable) {
			return new DirectPaymentSessionResult(
				mode: DirectPaymentSessionResult::MODE_CLIENT_SECRET,
				status: 'failed',
				message: 'Stripe PaymentIntent request failed.',
			);
		}

		if ($statusCode < 200 || $statusCode >= 300 || !is_string($data['id'] ?? null) || !is_string($data['client_secret'] ?? null)) {
			return new DirectPaymentSessionResult(
				mode: DirectPaymentSessionResult::MODE_CLIENT_SECRET,
				status: 'failed',
				message: 'Stripe payment session could not be created.',
			);
		}

		return new DirectPaymentSessionResult(
			mode: DirectPaymentSessionResult::MODE_CLIENT_SECRET,
			status: 'pending',
			gatewayReference: $data['id'],
			clientSecret: $data['client_secret'],
			publishableKey: $publishableKey,
		);
	}

	#[\Override]
	public function confirmSession(PaymentTransaction $transaction, array $context = []): array
	{
		$ref = $transaction->getGatewayReference();
		if (null === $ref || 1 !== preg_match('/^pi_[A-Za-z0-9_]+$/', $ref)) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Missing or invalid Stripe PaymentIntent reference.'];
		}

		$secretKey = is_string($context['secret_key'] ?? null) && '' !== trim($context['secret_key']) ?
			trim($context['secret_key']) :
			($this->credentialResolver?->resolveSecretKey($transaction->getSiteId()) ?? '');
		if ('' === $secretKey) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Stripe secret key is not configured.'];
		}

		$url = self::API_BASE.'/payment_intents/'.$ref;
		try {
			$response = $this->httpClient->request('GET', $url, [
				'auth_bearer' => $secretKey,
				'max_redirects' => 0,
				'timeout' => 10,
			]);
			$statusCode = $response->getStatusCode();
			$data = $response->toArray(false);
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $ref, 'message' => 'Unable to verify Stripe PaymentIntent status.'];
		}

		if ($statusCode < 200 || $statusCode >= 300) {
			return ['status' => 'failed', 'reference' => $ref, 'message' => 'Stripe verification failed.'];
		}

		$expected = $transaction->getAmount();
		$actualAmount = (int) ($data['amount'] ?? -1);
		$actualCurrency = strtoupper(is_string($data['currency'] ?? null) ? $data['currency'] : '');
		if ($actualAmount !== $expected->amountMinor || $actualCurrency !== strtoupper($expected->currencyCode)) {
			return ['status' => 'failed', 'reference' => $ref, 'message' => 'Stripe PaymentIntent amount or currency mismatch.'];
		}

		$stripeStatus = is_string($data['status'] ?? null) ? $data['status'] : '';

		return match ($stripeStatus) {
			'succeeded' => ['status' => 'captured', 'reference' => $ref, 'message' => null],
			'requires_capture' => ['status' => 'authorized', 'reference' => $ref, 'message' => null],
			default => ['status' => 'failed', 'reference' => $ref, 'message' => sprintf('Stripe PaymentIntent is in status "%s".', $stripeStatus)],
		};
	}
}
