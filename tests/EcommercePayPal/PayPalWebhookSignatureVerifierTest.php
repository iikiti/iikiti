<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\EcommercePayPal;

use iikiti\Extension\EcommercePayPal\Webhook\PayPalCertFetcherInterface;
use iikiti\Extension\EcommercePayPal\Webhook\PayPalWebhookSignatureVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class PayPalWebhookSignatureVerifierTest extends TestCase
{
	public function testVerifiesValidRsaSha256Signature(): void
	{
		[$privKey, $certPem] = $this->generateSelfSignedCert('api.paypal.com', 3600);
		$fetcher = self::createStub(PayPalCertFetcherInterface::class);
		$fetcher->method('fetchPem')->willReturn($certPem);

		$verifier = new PayPalWebhookSignatureVerifier($fetcher);
		$now = time();
		$body = '{"id":"WH-EVT-1","event_type":"PAYMENT.CAPTURE.COMPLETED"}';
		$txId = 'tx-123';
		$txTime = gmdate('Y-m-d\TH:i:s\Z', $now);
		$webhookId = 'WH-SECRET-1';
		$payload = sprintf('%s|%s|%s|%u', $txId, $txTime, $webhookId, crc32($body));
		openssl_sign($payload, $rawSig, $privKey, OPENSSL_ALGO_SHA256);

		$request = Request::create('/webhook', 'POST', [], [], [], [], $body);
		$request->headers->set('PAYPAL-TRANSMISSION-ID', $txId);
		$request->headers->set('PAYPAL-TRANSMISSION-TIME', $txTime);
		$request->headers->set('PAYPAL-CERT-URL', 'https://api.paypal.com/v1/notifications/certs/CERT-1');
		$request->headers->set('PAYPAL-AUTH-ALGO', 'SHA256withRSA');
		$request->headers->set('PAYPAL-TRANSMISSION-SIG', base64_encode($rawSig));

		self::assertTrue($verifier->verifyRequest($request, [$webhookId], $now));

		// Wrong signature fails closed.
		$request->headers->set('PAYPAL-TRANSMISSION-SIG', base64_encode('bad-sig'));
		self::assertFalse($verifier->verifyRequest($request, [$webhookId], $now));

		// Replay outside 300s window fails closed.
		$request->headers->set('PAYPAL-TRANSMISSION-SIG', base64_encode($rawSig));
		self::assertFalse($verifier->verifyRequest($request, [$webhookId], $now + 600));
	}

	public function testRejectsNonPayPalCertSubjectAndDisallowedCertUrl(): void
	{
		[$privKey, $certPem] = $this->generateSelfSignedCert('evil.example.com', 3600);
		$fetcher = self::createStub(PayPalCertFetcherInterface::class);
		$fetcher->method('fetchPem')->willReturn($certPem);

		$verifier = new PayPalWebhookSignatureVerifier($fetcher);
		$now = time();
		$body = '{"id":"WH-EVT-2"}';
		$txId = 'tx-456';
		$txTime = gmdate('Y-m-d\TH:i:s\Z', $now);
		$webhookId = 'WH-SECRET-1';
		$payload = sprintf('%s|%s|%s|%u', $txId, $txTime, $webhookId, crc32($body));
		openssl_sign($payload, $rawSig, $privKey, OPENSSL_ALGO_SHA256);

		$request = Request::create('/webhook', 'POST', [], [], [], [], $body);
		$request->headers->set('PAYPAL-TRANSMISSION-ID', $txId);
		$request->headers->set('PAYPAL-TRANSMISSION-TIME', $txTime);
		$request->headers->set('PAYPAL-CERT-URL', 'https://api.paypal.com/v1/notifications/certs/CERT-2');
		$request->headers->set('PAYPAL-AUTH-ALGO', 'SHA256withRSA');
		$request->headers->set('PAYPAL-TRANSMISSION-SIG', base64_encode($rawSig));

		self::assertFalse($verifier->verifyRequest($request, [$webhookId], $now));
		self::assertFalse($verifier->isAllowedCertUrl('https://evil.example.com/cert.pem'));
	}

	/**
	 * @return array{0: \OpenSSLAsymmetricKey, 1: string}
	 */
	private function generateSelfSignedCert(string $cn, int $daysOrSeconds): array
	{
		$privKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($privKey);
		$csr = openssl_csr_new(['commonName' => $cn], $privKey);
		self::assertNotFalse($csr);
		$x509 = openssl_csr_sign($csr, null, $privKey, max(1, (int) ceil($daysOrSeconds / 86400)));
		self::assertNotFalse($x509);
		$pem = '';
		openssl_x509_export($x509, $pem);

		return [$privKey, $pem];
	}
}
