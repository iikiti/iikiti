<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Webhook;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommercePayments\Contract\WebhookSignatureVerifierInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class PayPalWebhookSignatureVerifier implements WebhookSignatureVerifierInterface
{
	private const ALLOWED_CERT_HOSTS = [
		'api.paypal.com',
		'api-m.paypal.com',
		'api.sandbox.paypal.com',
		'api-m.sandbox.paypal.com',
	];

	private const REPLAY_TOLERANCE_SECONDS = 300;

	public function __construct(
		private ?PayPalCertFetcherInterface $certFetcher = null,
	) {
	}

	#[\Override]
	public function getGatewayCode(): string
	{
		return 'paypal';
	}

	#[\Override]
	public function verifyRequest(Request $request, #[\SensitiveParameter] array $signingSecrets, ?int $now = null): bool
	{
		$transmissionId = $request->headers->get('PAYPAL-TRANSMISSION-ID', '');
		$transmissionTime = $request->headers->get('PAYPAL-TRANSMISSION-TIME', '');
		$certUrl = $request->headers->get('PAYPAL-CERT-URL', '');
		$signature = $request->headers->get('PAYPAL-TRANSMISSION-SIG', '');
		$authAlgo = $request->headers->get('PAYPAL-AUTH-ALGO', '');

		if (
			'' === $transmissionId ||
			'' === $transmissionTime ||
			'' === $certUrl ||
			'' === $signature ||
			'sha256withrsa' !== strtolower(trim($authAlgo)) ||
			[] === $signingSecrets ||
			null === $this->certFetcher
		) {
			return false;
		}

		// Anti-SSRF: strictly validate PAYPAL-CERT-URL scheme and allowlisted PayPal hosts.
		if (!$this->isAllowedCertUrl($certUrl)) {
			return false;
		}

		$timestamp = strtotime($transmissionTime);
		if (false === $timestamp) {
			return false;
		}
		$nowTs = $now ?? time();
		if (abs($nowTs - $timestamp) > self::REPLAY_TOLERANCE_SECONDS) {
			return false;
		}

		$decodedSig = base64_decode($signature, true);
		if (false === $decodedSig || '' === $decodedSig) {
			return false;
		}

		$pem = $this->certFetcher->fetchPem($certUrl);
		if (null === $pem) {
			return false;
		}

		$x509 = @openssl_x509_read($pem);
		if (false === $x509) {
			return false;
		}

		$parsed = @openssl_x509_parse($x509);
		if (!is_array($parsed) || !$this->isValidPayPalCertificate($parsed, $nowTs)) {
			return false;
		}

		$publicKey = @openssl_pkey_get_public($x509);
		if (false === $publicKey) {
			return false;
		}

		$rawBody = $request->getContent();
		$crc = sprintf('%u', crc32($rawBody));
		foreach ($signingSecrets as $webhookId) {
			if ('' === $webhookId) {
				continue;
			}
			$signedPayload = sprintf('%s|%s|%s|%s', $transmissionId, $transmissionTime, $webhookId, $crc);
			if (1 === @openssl_verify($signedPayload, $decodedSig, $publicKey, OPENSSL_ALGO_SHA256)) {
				return true;
			}
		}

		return false;
	}

	public function isAllowedCertUrl(string $certUrl): bool
	{
		try {
			$parsed = UriHelper::parseAbsoluteAuthorityUrl($certUrl, ['https'], allowCredentials: false);
		} catch (\InvalidArgumentException) {
			return false;
		}

		if (null === $parsed) {
			return false;
		}
		$host = $parsed->getAsciiHost();

		return null !== $host && in_array(strtolower($host), self::ALLOWED_CERT_HOSTS, true);
	}

	/**
	 * @param array<string, mixed> $parsed
	 */
	private function isValidPayPalCertificate(array $parsed, int $nowTs): bool
	{
		$validFrom = is_int($parsed['validFrom_time_t'] ?? null) ? $parsed['validFrom_time_t'] : null;
		$validTo = is_int($parsed['validTo_time_t'] ?? null) ? $parsed['validTo_time_t'] : null;
		if (null === $validFrom || null === $validTo || $nowTs < $validFrom || $nowTs > $validTo) {
			return false;
		}

		$names = [];
		if (is_array($parsed['subject'] ?? null) && is_string($parsed['subject']['CN'] ?? null)) {
			$names[] = strtolower(trim($parsed['subject']['CN']));
		}
		if (is_array($parsed['extensions'] ?? null) && is_string($parsed['extensions']['subjectAltName'] ?? null)) {
			foreach (explode(',', $parsed['extensions']['subjectAltName']) as $entry) {
				$entry = trim($entry);
				if (str_starts_with(strtoupper($entry), 'DNS:')) {
					$names[] = strtolower(trim(substr($entry, 4)));
				}
			}
		}

		foreach ($names as $name) {
			if ('paypal.com' === $name || str_ends_with($name, '.paypal.com')) {
				return true;
			}
		}

		return false;
	}
}
