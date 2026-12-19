<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAdyen\Gateway;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommercePayments\Config\GatewayCredentialResolver;
use iikiti\Extension\EcommercePayments\Contract\PaymentMethodUpdaterInterface;

/**
 * PCI SAQ-A hosted card-update adapter for Adyen Checkout Sessions (zero-auth).
 */
final readonly class AdyenPaymentMethodUpdater implements PaymentMethodUpdaterInterface
{
	private const array ALLOWED_REDIRECT_HOSTS = [
		'checkoutshopper-live.adyen.com',
		'checkoutshopper-test.adyen.com',
		'live.adyen.com',
		'test.adyen.com',
	];

	public function __construct(
		private GatewayCredentialResolver $credentialResolver,
		private AdyenSdkAdapterInterface $adapter,
	) {
	}

	#[\Override]
	public function getCode(): string
	{
		return 'adyen';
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
		unset($externalSubscriptionId, $cancelUrl);

		$creds = $this->credentialResolver->resolveApiCredentials($siteId, 'adyen');
		if ([] === $creds) {
			return ['redirectUrl' => null, 'sessionId' => null, 'error' => 'Adyen credentials are not configured.'];
		}

		if (null === UriHelper::parseAbsoluteAuthorityUrl($returnUrl, ['https'], allowCredentials: false)) {
			return ['redirectUrl' => null, 'sessionId' => null, 'error' => 'Invalid HTTPS return URL.'];
		}

		$shopperReference = null !== $externalCustomerId && '' !== trim($externalCustomerId) ?
			trim($externalCustomerId) :
			sprintf('site:%d:user:%d', $siteId, $userId);
		$currency = null !== $currencyCode && 1 === preg_match('/^[A-Za-z]{3}$/', trim($currencyCode)) ?
			strtoupper(trim($currencyCode)) :
			'USD';

		$merchantRef = sprintf('adyen_upd_%d_%d_%s', $siteId, $userId, bin2hex(random_bytes(6)));
		$res = $this->adapter->createUpdateSession(
			$creds,
			$shopperReference,
			$currency,
			$returnUrl,
			$merchantRef,
		);

		$redirectUrl = is_string($res['redirectUrl'] ?? null) ? trim($res['redirectUrl']) : '';
		$parsedRedirect = '' !== $redirectUrl ? UriHelper::parseAbsoluteAuthorityUrl($redirectUrl, ['https'], allowCredentials: false) : null;
		$redirectHost = $parsedRedirect?->getAsciiHost();
		if (null === $redirectHost || !self::isAllowedAdyenHost($redirectHost)) {
			return [
				'redirectUrl' => null,
				'sessionId' => null,
				'externalCustomerId' => $shopperReference,
				'merchantReference' => $merchantRef,
				'error' => $res['error'] ?? 'Adyen returned an invalid redirect URL.',
			];
		}

		return [
			'redirectUrl' => $redirectUrl,
			'sessionId' => $res['sessionId'],
			'externalCustomerId' => $res['externalCustomerId'] ?? $shopperReference,
			'merchantReference' => $res['merchantReference'] ?? $merchantRef,
			'error' => $res['error'],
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
		$cleanSession = trim($sessionId);
		if (1 !== preg_match('/^[A-Za-z0-9_-]{8,191}$/', $cleanSession)) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Invalid Adyen session ID.'];
		}

		$creds = $this->credentialResolver->resolveApiCredentials($siteId, 'adyen');
		if ([] === $creds) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Adyen credentials are not configured.'];
		}

		$expectedShopper = null !== $expectedCustomerId && '' !== trim($expectedCustomerId) ?
			trim($expectedCustomerId) :
			sprintf('site:%d:user:%d', $siteId, $userId);

		return $this->adapter->getSessionResult($creds, $cleanSession, $expectedShopper, $sessionResult);
	}

	private static function isAllowedAdyenHost(string $host): bool
	{
		$normalized = strtolower($host);

		return in_array($normalized, self::ALLOWED_REDIRECT_HOSTS, true) || str_ends_with($normalized, '.adyen.com');
	}
}
