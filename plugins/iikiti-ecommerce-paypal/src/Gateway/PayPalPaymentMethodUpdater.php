<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Gateway;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver;
use iikiti\Extension\EcommercePayments\Contract\PaymentMethodUpdaterInterface;

/**
 * PCI SAQ-A hosted card-update adapter using PayPal Vault v3 Setup/Payment Tokens.
 */
final readonly class PayPalPaymentMethodUpdater implements PaymentMethodUpdaterInterface
{
	private const array ALLOWED_REDIRECT_HOSTS = [
		'www.paypal.com',
		'www.sandbox.paypal.com',
	];

	public function __construct(
		private GatewayCredentialResolver $credentialResolver,
		private PayPalSdkAdapterInterface $adapter,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'paypal';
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

		$creds = $this->credentialResolver->resolveApiCredentials($siteId, 'paypal');
		if ([] === $creds) {
			return ['redirectUrl' => null, 'sessionId' => null, 'error' => 'PayPal credentials are not configured.'];
		}

		if (
			null === UriHelper::parseAbsoluteAuthorityUrl($returnUrl, ['https'], allowCredentials: false) ||
			null === UriHelper::parseAbsoluteAuthorityUrl($cancelUrl, ['https'], allowCredentials: false)
		) {
			return ['redirectUrl' => null, 'sessionId' => null, 'error' => 'Invalid HTTPS return or cancel URL.'];
		}

		$res = $this->adapter->createVaultSetupToken(
			$creds,
			$externalCustomerId,
			$returnUrl,
			$cancelUrl,
			sprintf('pp_setup_%d_%d_%s', $siteId, $userId, bin2hex(random_bytes(6))),
		);

		$redirectUrl = is_string($res['redirectUrl'] ?? null) ? trim($res['redirectUrl']) : '';
		$parsedRedirect = '' !== $redirectUrl ? UriHelper::parseAbsoluteAuthorityUrl($redirectUrl, ['https'], allowCredentials: false) : null;
		$redirectHost = $parsedRedirect?->getAsciiHost();
		if (null === $redirectHost || !in_array(strtolower($redirectHost), self::ALLOWED_REDIRECT_HOSTS, true)) {
			return ['redirectUrl' => null, 'sessionId' => null, 'error' => $res['error'] ?? 'PayPal returned an invalid approval URL.'];
		}

		return $res;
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
		unset($userId, $sessionResult);

		$cleanSetupToken = trim($sessionId);
		if (1 !== preg_match('/^[A-Za-z0-9_-]{6,191}$/', $cleanSetupToken)) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Invalid PayPal setup token ID.'];
		}

		$creds = $this->credentialResolver->resolveApiCredentials($siteId, 'paypal');
		if ([] === $creds) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'PayPal credentials are not configured.'];
		}

		// Deterministic PayPal-Request-Id prevents duplicate vault token creation on concurrent sync + async confirmation.
		$idempotencyKey = 'pp_vault_'.substr(hash('sha256', $cleanSetupToken), 0, 32);

		return $this->adapter->createPaymentTokenFromSetupToken($creds, $cleanSetupToken, $expectedCustomerId, $idempotencyKey);
	}
}
