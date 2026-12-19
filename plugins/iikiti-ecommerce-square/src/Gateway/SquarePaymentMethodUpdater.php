<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Gateway;

use iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver;
use iikiti\Extension\EcommercePayments\Contract\NonceCardUpdaterInterface;
use iikiti\Extension\EcommercePayments\Contract\PaymentMethodUpdaterInterface;

/**
 * Square card-updater adapter using Web Payments SDK single-use nonces exchanged
 * server-side via Cards API (CreateCard). Hosted redirect sessions are unsupported.
 */
final readonly class SquarePaymentMethodUpdater implements PaymentMethodUpdaterInterface, NonceCardUpdaterInterface
{
	public function __construct(
		private GatewayCredentialResolver $credentialResolver,
		private SquareSdkAdapterInterface $adapter,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'square';
	}

	#[\Override]
	public function supportsHostedUpdateSession(): bool
	{
		return false;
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
		unset($siteId, $userId, $externalSubscriptionId, $returnUrl, $cancelUrl, $externalCustomerId, $currencyCode);

		return ['redirectUrl' => null, 'sessionId' => null, 'error' => 'Use Square Web Payments SDK nonce flow.'];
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
		unset($siteId, $userId, $sessionId, $expectedCustomerId, $sessionResult);

		return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Square does not support hosted session confirmation.'];
	}

	#[\Override]
	public function getClientConfig(int $siteId): ?array
	{
		$creds = $this->credentialResolver->resolveApiCredentials($siteId, 'square');
		$appId = is_string($creds['application_id'] ?? null) ? trim($creds['application_id']) : '';
		$locationId = is_string($creds['location_id'] ?? null) ? trim($creds['location_id']) : '';
		$accessToken = is_string($creds['access_token'] ?? null) ? trim($creds['access_token']) : '';
		if ('' === $appId || '' === $locationId || '' === $accessToken) {
			return null;
		}

		$env = 'production' === ($creds['environment'] ?? 'sandbox') ? 'production' : 'sandbox';

		// Strictly public IDs only — never return access_token.
		return [
			'environment' => $env,
			'applicationId' => $appId,
			'locationId' => $locationId,
		];
	}

	#[\Override]
	public function saveCardFromNonce(
		int $siteId,
		int $userId,
		#[\SensitiveParameter]
		string $nonce,
		#[\SensitiveParameter]
		?string $externalCustomerId,
		string $idempotencyKey,
	): array {
		$cleanNonce = trim($nonce);
		if (1 !== preg_match('/^[A-Za-z0-9:_-]{8,255}$/', $cleanNonce)) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Invalid Square payment tokenization nonce.'];
		}

		$creds = $this->credentialResolver->resolveApiCredentials($siteId, 'square');
		$accessToken = is_string($creds['access_token'] ?? null) ? trim($creds['access_token']) : '';
		if ([] === $creds || '' === $accessToken) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Square credentials are not configured.'];
		}

		$customerId = null !== $externalCustomerId ? trim($externalCustomerId) : '';
		if ('' === $customerId) {
			$custKey = substr(hash('sha256', sprintf('sq_cust:%d:%d', $siteId, $userId)), 0, 40);
			$custRes = $this->adapter->createCustomer($creds, $siteId, $userId, $custKey);
			if ('created' !== $custRes['status'] || !is_string($custRes['customerId']) || '' === $custRes['customerId']) {
				return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => $custRes['error'] ?? 'Failed to create Square customer.'];
			}
			$customerId = $custRes['customerId'];
		}

		$cardKey = substr(hash('sha256', $idempotencyKey), 0, 40);
		$cardRes = $this->adapter->createCardFromNonce($creds, $cleanNonce, $customerId, $cardKey);
		$cardId = $cardRes['cardId'];
		$returnedCustomerId = $cardRes['customerId'];

		if ('created' !== $cardRes['status'] || !is_string($cardId) || '' === $cardId) {
			// Return externalCustomerId even on card failure so caller persists it and avoids orphaned customers.
			return [
				'status' => 'failed',
				'paymentMethodTokenRef' => null,
				'externalCustomerId' => $customerId,
				'error' => $cardRes['error'] ?? 'Failed to save Square card on file.',
			];
		}

		// Fail closed when Square omits or mismatches card.customerId.
		if (!is_string($returnedCustomerId) || '' === trim($returnedCustomerId) || !hash_equals($customerId, trim($returnedCustomerId))) {
			return [
				'status' => 'failed',
				'paymentMethodTokenRef' => null,
				'externalCustomerId' => $customerId,
				'error' => 'Square card customer verification failed.',
			];
		}

		return [
			'status' => 'updated',
			'paymentMethodTokenRef' => $cardId,
			'externalCustomerId' => $customerId,
			'error' => null,
		];
	}
}
