<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceStripe\Terminal;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCore\Contract\PosTerminalDriverInterface;
use iikiti\Extension\EcommerceCore\Contract\PosTerminalPaymentResult;
use iikiti\Extension\EcommerceCore\Contract\PosTerminalPaymentStatus;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceStripe\Config\StripeCredentialResolver;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Server-driven Stripe Terminal Readers API driver for tablet POS checkout.
 */
final readonly class StripeTerminalDriver implements PosTerminalDriverInterface
{
	private const string API_BASE = 'https://api.stripe.com/v1';

	public function __construct(
		private HttpClientInterface $httpClient,
		private StripeCredentialResolver $credentialResolver,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'stripe_terminal';
	}

	#[\Override]
	public function listReaders(int $siteId, ?string $locationFilter = null): array
	{
		$secretKey = $this->credentialResolver->resolveSecretKey($siteId);
		if (null === $secretKey) {
			return [];
		}

		$query = ['limit' => 100];
		if (null !== $locationFilter && '' !== trim($locationFilter)) {
			$query['location'] = trim($locationFilter);
		}

		$url = $this->validatedUrl('/terminal/readers');
		try {
			$response = $this->httpClient->request('GET', $url, [
				'auth_bearer' => $secretKey,
				'query' => $query,
				'timeout' => 15,
				'max_redirects' => 0,
			]);
			if ($response->getStatusCode() >= 400) {
				return [];
			}
			$data = $response->toArray(false);
		} catch (\Throwable) {
			return [];
		}
		$readers = [];
		foreach ($data['data'] ?? [] as $row) {
			if (!is_array($row) || !is_string($row['id'] ?? null)) {
				continue;
			}
			$readers[] = [
				'externalId' => $row['id'],
				'label' => is_string($row['label'] ?? null) && '' !== trim($row['label']) ? trim($row['label']) : $row['id'],
				'status' => is_string($row['status'] ?? null) ? $row['status'] : 'unknown',
				'deviceType' => is_string($row['device_type'] ?? null) ? $row['device_type'] : 'unknown',
			];
		}

		return $readers;
	}

	#[\Override]
	public function initiatePayment(
		int $siteId,
		string $externalTerminalId,
		Money $amount,
		string $idempotencyKey,
		array $metadata = [],
	): PosTerminalPaymentResult {
		$secretKey = $this->credentialResolver->resolveSecretKey($siteId);
		if (null === $secretKey) {
			return new PosTerminalPaymentResult(state: 'failed', failureReason: 'Stripe credentials are not configured for this site.');
		}

		try {
			$piBody = [
				'amount' => $amount->amountMinor,
				'currency' => strtolower($amount->currencyCode),
				'payment_method_types' => ['card_present'],
				'capture_method' => 'automatic',
				'metadata' => [
					'site_id' => (string) $siteId,
					...array_filter($metadata, 'is_scalar'),
				],
			];
			$piResponse = $this->httpClient->request('POST', $this->validatedUrl('/payment_intents'), [
				'auth_bearer' => $secretKey,
				'headers' => ['Idempotency-Key' => $idempotencyKey.'_pi'],
				'body' => $piBody,
				'timeout' => 15,
				'max_redirects' => 0,
			]);
			$piData = $piResponse->toArray(false);
			if ($piResponse->getStatusCode() >= 400 || !is_string($piData['id'] ?? null)) {
				return new PosTerminalPaymentResult(state: 'failed', failureReason: 'Stripe declined or rejected the terminal payment request.');
			}
			$paymentIntentId = $piData['id'];

			$procResponse = $this->httpClient->request('POST', $this->validatedUrl(sprintf('/terminal/readers/%s/process_payment_intent', rawurlencode($externalTerminalId))), [
				'auth_bearer' => $secretKey,
				'headers' => ['Idempotency-Key' => $idempotencyKey.'_reader'],
				'body' => ['payment_intent' => $paymentIntentId],
				'timeout' => 15,
				'max_redirects' => 0,
			]);
			if ($procResponse->getStatusCode() >= 400) {
				return new PosTerminalPaymentResult(state: 'failed', externalCheckoutId: $paymentIntentId, failureReason: 'Stripe Terminal reader could not start the payment.');
			}

			return new PosTerminalPaymentResult(
				state: 'in_progress',
				externalCheckoutId: $paymentIntentId,
			);
		} catch (\Throwable) {
			return new PosTerminalPaymentResult(state: 'failed', failureReason: 'Stripe Terminal communication error.');
		}
	}

	#[\Override]
	public function getPaymentStatus(int $siteId, string $externalCheckoutId): PosTerminalPaymentStatus
	{
		$secretKey = $this->credentialResolver->resolveSecretKey($siteId);
		if (null === $secretKey) {
			return new PosTerminalPaymentStatus(state: 'failed', externalCheckoutId: $externalCheckoutId, failureReason: 'Stripe credentials missing.');
		}

		try {
			$response = $this->httpClient->request('GET', $this->validatedUrl('/payment_intents/'.rawurlencode($externalCheckoutId)), [
				'auth_bearer' => $secretKey,
				'timeout' => 15,
				'max_redirects' => 0,
			]);
			$data = $response->toArray(false);
			$stripeStatus = is_string($data['status'] ?? null) ? $data['status'] : 'unknown';

			$hasLastError = is_array($data['last_payment_error'] ?? null) && [] !== $data['last_payment_error'];

			$state = match ($stripeStatus) {
				'succeeded' => 'succeeded',
				'canceled' => 'cancelled',
				// Stripe Terminal keeps PaymentIntent in requires_payment_method while waiting for tap/insert/swipe.
				'requires_payment_method' => $hasLastError ? 'failed' : 'in_progress',
				'processing', 'requires_capture', 'requires_confirmation', 'requires_action' => 'in_progress',
				default => 'pending',
			};
			$failureReason = 'failed' === $state ? 'Card-present payment failed on the terminal.' : null;

			return new PosTerminalPaymentStatus(
				state: $state,
				externalCheckoutId: $externalCheckoutId,
				failureReason: $failureReason,
			);
		} catch (\Throwable) {
			return new PosTerminalPaymentStatus(state: 'in_progress', externalCheckoutId: $externalCheckoutId);
		}
	}

	#[\Override]
	public function cancelPayment(int $siteId, string $externalTerminalId, string $externalCheckoutId): void
	{
		$secretKey = $this->credentialResolver->resolveSecretKey($siteId);
		if (null === $secretKey) {
			return;
		}

		try {
			$this->httpClient->request('POST', $this->validatedUrl(sprintf('/terminal/readers/%s/cancel_action', rawurlencode($externalTerminalId))), [
				'auth_bearer' => $secretKey,
				'timeout' => 15,
				'max_redirects' => 0,
			])->getStatusCode();
		} catch (\Throwable) {
			// Best-effort reader cancel before cancelling PaymentIntent.
		}

		try {
			$this->httpClient->request('POST', $this->validatedUrl(sprintf('/payment_intents/%s/cancel', rawurlencode($externalCheckoutId))), [
				'auth_bearer' => $secretKey,
				'timeout' => 15,
				'max_redirects' => 0,
			])->getStatusCode();
		} catch (\Throwable) {
			// Best-effort PaymentIntent cancel.
		}
	}

	private function validatedUrl(string $path): string
	{
		$url = self::API_BASE.$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url)) {
			throw new \RuntimeException('Invalid Stripe API URL.');
		}

		return $url;
	}
}
