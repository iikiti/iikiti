<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceStripe\Gateway;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommercePayments\Contract\PaymentMethodUpdaterInterface;
use iikiti\Extension\EcommerceStripe\Config\StripeCredentialResolver;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * PCI SAQ-A hosted card-update adapter using Stripe Checkout `mode=setup`.
 * Lazily creates a Stripe Customer ID when absent and verifies ownership server-side.
 */
final readonly class StripePaymentMethodUpdater implements PaymentMethodUpdaterInterface
{
	private const string API_BASE = 'https://api.stripe.com/v1';
	private const array ALLOWED_REDIRECT_HOSTS = ['checkout.stripe.com'];

	public function __construct(
		private HttpClientInterface $httpClient,
		private ?StripeCredentialResolver $credentialResolver = null,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'stripe';
	}

	#[\Override]
	public function supportsHostedUpdateSession(): bool
	{
		return true;
	}

	#[\Override]
	public function createUpdateSession(
		int $siteId,
		int $userId,
		?string $externalSubscriptionId,
		string $returnUrl,
		string $cancelUrl,
		#[\SensitiveParameter]
		?string $externalCustomerId = null,
		?string $currencyCode = null,
	): array {
		unset($externalSubscriptionId, $currencyCode);

		$secretKey = $this->credentialResolver?->resolveSecretKey($siteId) ?? '';
		if ('' === $secretKey) {
			return ['redirectUrl' => null, 'sessionId' => null, 'error' => 'Stripe secret key is not configured.'];
		}

		if (
			null === UriHelper::parseAbsoluteAuthorityUrl($returnUrl, ['https'], allowCredentials: false) ||
			null === UriHelper::parseAbsoluteAuthorityUrl($cancelUrl, ['https'], allowCredentials: false)
		) {
			return ['redirectUrl' => null, 'sessionId' => null, 'error' => 'Invalid HTTPS return or cancel URL.'];
		}

		$customerId = null !== $externalCustomerId ? trim($externalCustomerId) : '';
		if ('' === $customerId) {
			$customerRes = $this->request('POST', '/customers', $secretKey, [
				'metadata[iikiti_site_id]' => (string) $siteId,
				'metadata[iikiti_user_id]' => (string) $userId,
			], sprintf('cust:%d:%d', $siteId, $userId));

			$createdId = $customerRes['body']['id'] ?? null;
			if (!$customerRes['ok'] || !is_string($createdId) || '' === $createdId) {
				return ['redirectUrl' => null, 'sessionId' => null, 'error' => $customerRes['error'] ?? 'Failed to create Stripe customer.'];
			}
			$customerId = $createdId;
		}

		$separator = str_contains($returnUrl, '?') ? '&' : '?';
		$successUrl = $returnUrl.$separator.'session_id={CHECKOUT_SESSION_ID}';

		$sessionRes = $this->request('POST', '/checkout/sessions', $secretKey, [
			'mode' => 'setup',
			'customer' => $customerId,
			'payment_method_types[0]' => 'card',
			'success_url' => $successUrl,
			'cancel_url' => $cancelUrl,
			'metadata[iikiti_site_id]' => (string) $siteId,
			'metadata[iikiti_user_id]' => (string) $userId,
		], sprintf('cs_setup:%d:%d:%s', $siteId, $userId, bin2hex(random_bytes(8))));

		$sessionId = $sessionRes['body']['id'] ?? null;
		$redirectUrl = $sessionRes['body']['url'] ?? null;
		$parsedRedirect = is_string($redirectUrl) ? UriHelper::parseAbsoluteAuthorityUrl($redirectUrl, ['https'], allowCredentials: false) : null;
		$redirectHost = $parsedRedirect?->getAsciiHost();
		if (
			!$sessionRes['ok'] ||
			!is_string($sessionId) || '' === $sessionId ||
			null === $redirectHost ||
			!in_array(strtolower($redirectHost), self::ALLOWED_REDIRECT_HOSTS, true)
		) {
			// Always return externalCustomerId so caller persists lazily created customer even on session failure.
			return [
				'redirectUrl' => null,
				'sessionId' => null,
				'externalCustomerId' => $customerId,
				'error' => $sessionRes['error'] ?? 'Failed to create Stripe setup session.',
			];
		}

		return [
			'redirectUrl' => $redirectUrl,
			'sessionId' => $sessionId,
			'externalCustomerId' => $customerId,
			'error' => null,
		];
	}

	#[\Override]
	public function confirmUpdateSession(
		int $siteId,
		int $userId,
		string $sessionId,
		#[\SensitiveParameter]
		?string $expectedCustomerId = null,
		#[\SensitiveParameter]
		?string $sessionResult = null,
	): array {
		unset($sessionResult);
		$cleanSession = trim($sessionId);
		if (1 !== preg_match('/^cs_[A-Za-z0-9_]+$/', $cleanSession)) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Invalid Stripe Checkout session ID.'];
		}

		$secretKey = $this->credentialResolver?->resolveSecretKey($siteId) ?? '';
		if ('' === $secretKey) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Stripe secret key is not configured.'];
		}

		$res = $this->request(
			'GET',
			'/checkout/sessions/'.$cleanSession,
			$secretKey,
			query: ['expand' => ['setup_intent']],
		);
		if (!$res['ok']) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => $res['error'] ?? 'Unable to verify Stripe setup session.'];
		}

		$body = $res['body'];
		$status = $body['status'] ?? null;
		$mode = $body['mode'] ?? null;
		$customer = is_string($body['customer'] ?? null) ? $body['customer'] : '';
		$metadata = is_array($body['metadata'] ?? null) ? $body['metadata'] : [];

		if ('setup' !== $mode) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Stripe session is not a setup session.'];
		}
		if ('complete' !== $status) {
			return ['status' => 'pending', 'paymentMethodTokenRef' => null, 'error' => 'Stripe setup session is not yet complete.'];
		}

		$expectedCust = null !== $expectedCustomerId ? trim($expectedCustomerId) : '';
		if ('' !== $expectedCust && !hash_equals($expectedCust, $customer)) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Stripe customer mismatch.'];
		}

		// Stripe returns metadata values as strings.
		if (($metadata['iikiti_site_id'] ?? null) !== (string) $siteId || ($metadata['iikiti_user_id'] ?? null) !== (string) $userId) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Stripe session ownership verification failed.'];
		}

		$setupIntent = is_array($body['setup_intent'] ?? null) ? $body['setup_intent'] : [];
		$paymentMethod = $setupIntent['payment_method'] ?? null;
		if ('succeeded' !== ($setupIntent['status'] ?? null) || !is_string($paymentMethod) || '' === trim($paymentMethod)) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Stripe setup intent did not succeed.'];
		}

		return [
			'status' => 'updated',
			'paymentMethodTokenRef' => trim($paymentMethod),
			'externalCustomerId' => '' !== $customer ? $customer : null,
			'error' => null,
		];
	}

	/**
	 * @param array<string, scalar>              $body
	 * @param array<string, scalar|list<string>> $query
	 *
	 * @return array{ok: bool, body: array<string, mixed>, error: string|null}
	 */
	private function request(
		string $method,
		string $path,
		#[\SensitiveParameter]
		string $secretKey,
		array $body = [],
		?string $idempotencyKey = null,
		array $query = [],
	): array {
		$url = self::API_BASE.$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			return ['ok' => false, 'body' => [], 'error' => 'Invalid Stripe API URL.'];
		}

		$headers = ['Authorization' => 'Bearer '.$secretKey];
		if (null !== $idempotencyKey && '' !== $idempotencyKey) {
			$headers['Idempotency-Key'] = $idempotencyKey;
		}

		$options = [
			'headers' => $headers,
			'max_redirects' => 0,
			'timeout' => 15.0,
		];
		if ('GET' === $method && [] !== $query) {
			$options['query'] = $query;
		} elseif ('POST' === $method) {
			$options['body'] = $body;
		}

		try {
			$response = $this->httpClient->request($method, $url, $options);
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
