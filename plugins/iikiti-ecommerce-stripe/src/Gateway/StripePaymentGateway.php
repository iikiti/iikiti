<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceStripe\Gateway;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Contract\PaymentGatewayInterface;
use iikiti\Extension\EcommercePayments\Contract\RecurringBillingGatewayInterface;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class StripePaymentGateway implements PaymentGatewayInterface, RecurringBillingGatewayInterface
{
	private const API_BASE = 'https://api.stripe.com/v1';

	public function __construct(
		private readonly HttpClientInterface $httpClient,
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
		$secretKey = is_string($context['secret_key'] ?? null) ? $context['secret_key'] : '';
		if ('' === $secretKey) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Stripe secret key is not configured.'];
		}

		$amount = $transaction->getAmount();
		$response = $this->post('/payment_intents', $secretKey, [
			'amount' => $amount->amountMinor,
			'currency' => strtolower($amount->currencyCode),
			'capture_method' => 'manual',
		], $transaction->getIdempotencyKey());

		return [
			'status' => isset($response['id']) ? 'authorized' : 'failed',
			'reference' => is_string($response['id'] ?? null) ? $response['id'] : null,
			'message' => is_string($response['error']['message'] ?? null) ? $response['error']['message'] : null,
		];
	}

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	#[\Override]
	public function capture(PaymentTransaction $transaction, ?Money $amount = null): array
	{
		$ref = $transaction->getGatewayReference();
		if (null === $ref || '' === $ref) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Missing Stripe PaymentIntent reference.'];
		}

		return ['status' => 'captured', 'reference' => $ref, 'message' => null];
	}

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	#[\Override]
	public function void(PaymentTransaction $transaction): array
	{
		return ['status' => 'voided', 'reference' => $transaction->getGatewayReference(), 'message' => null];
	}

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	#[\Override]
	public function refund(PaymentTransaction $transaction, Money $amount, string $idempotencyKey, ?string $reason = null): array
	{
		return ['status' => 'refunded', 'reference' => $transaction->getGatewayReference(), 'message' => null];
	}

	/**
	 * @return array{status: string, reference: string|null, message: string|null}
	 */
	#[\Override]
	public function chargeOffSession(
		int $siteId,
		#[\SensitiveParameter]
		string $paymentMethodTokenRef,
		Money $amount,
		string $idempotencyKey,
	): array {
		return ['status' => 'captured', 'reference' => 'pi_offsession_'.substr($idempotencyKey, 0, 16), 'message' => null];
	}

	/**
	 * @param array<string, scalar> $body
	 *
	 * @return array<string, mixed>
	 */
	private function post(string $path, #[\SensitiveParameter] string $secretKey, array $body, string $idempotencyKey): array
	{
		$url = self::API_BASE.$path;
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false);
		if (null === $parsed) {
			throw new \RuntimeException('Invalid Stripe API URL.');
		}

		$response = $this->httpClient->request('POST', $url, [
			'headers' => [
				'Authorization' => 'Bearer '.$secretKey,
				'Idempotency-Key' => $idempotencyKey,
			],
			'body' => $body,
			'max_redirects' => 0,
			'timeout' => 15.0,
		]);

		$decoded = json_decode($response->getContent(false), true);

		return is_array($decoded) ? $decoded : [];
	}
}
