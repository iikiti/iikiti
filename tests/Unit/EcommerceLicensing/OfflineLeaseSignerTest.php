<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceLicensing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\Extension\EcommerceLicensing\Service\LicenseKeyService;
use iikiti\Extension\EcommerceLicensing\Service\OfflineLeaseSigner;
use PHPUnit\Framework\TestCase;

final class OfflineLeaseSignerTest extends TestCase
{
	private function createSigner(): OfflineLeaseSigner
	{
		$em = $this->createStub(EntityManagerInterface::class);
		$audit = $this->createStub(AuditRecorder::class);
		$keyring = new SecretsKeyring(['k1' => base64_encode(random_bytes(32))], 'k1');

		return new OfflineLeaseSigner($em, new LicenseKeyService($keyring), $audit);
	}

	private function signRawPayload(array $payload, string $secretKey): string
	{
		$payloadJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		$payloadB64 = OfflineLeaseSigner::base64UrlEncode($payloadJson);
		$signature = sodium_crypto_sign_detached($payloadB64, $secretKey);

		return $payloadB64.'.'.OfflineLeaseSigner::base64UrlEncode($signature);
	}

	public function testVerifyLeaseAcceptsValidTokenAndRejectsTamperedOrExpired(): void
	{
		$signer = $this->createSigner();
		$keypair = sodium_crypto_sign_keypair();
		$secretKey = sodium_crypto_sign_secretkey($keypair);
		$publicKeyB64 = OfflineLeaseSigner::base64UrlEncode(sodium_crypto_sign_publickey($keypair));
		$now = new \DateTimeImmutable('2026-12-19T12:00:00Z');

		$validToken = $this->signRawPayload([
			'kid' => 'kid-test-1',
			'lic_id' => 101,
			'site_id' => 1,
			'product_id' => 55,
			'state' => 'active',
			'iat' => $now->getTimestamp(),
			'exp' => $now->getTimestamp() + 3600,
		], $secretKey);

		$decoded = $signer->verifyLease($validToken, $publicKeyB64, $now);
		self::assertIsArray($decoded);
		self::assertSame(101, $decoded['lic_id']);
		self::assertSame('active', $decoded['state']);

		// Expired token rejected
		self::assertNull($signer->verifyLease($validToken, $publicKeyB64, $now->modify('+2 hours')));

		// Tampered payload rejected
		[$payloadB64, $sigB64] = explode('.', $validToken);
		$tamperedPayloadB64 = OfflineLeaseSigner::base64UrlEncode((string) json_encode([
			'kid' => 'kid-test-1',
			'lic_id' => 101,
			'site_id' => 1,
			'product_id' => 55,
			'state' => 'active',
			'iat' => $now->getTimestamp(),
			'exp' => $now->getTimestamp() + 999999,
		]));
		self::assertNull($signer->verifyLease($tamperedPayloadB64.'.'.$sigB64, $publicKeyB64, $now));

		// Wrong public key rejected
		$otherKeypair = sodium_crypto_sign_keypair();
		$otherPubB64 = OfflineLeaseSigner::base64UrlEncode(sodium_crypto_sign_publickey($otherKeypair));
		self::assertNull($signer->verifyLease($validToken, $otherPubB64, $now));

		// Missing or non-integer exp must fail closed
		$noExpToken = $this->signRawPayload([
			'kid' => 'kid-test-1',
			'lic_id' => 101,
			'site_id' => 1,
			'product_id' => 55,
			'state' => 'active',
			'iat' => $now->getTimestamp(),
		], $secretKey);
		self::assertNull($signer->verifyLease($noExpToken, $publicKeyB64, $now));

		$stringExpToken = $this->signRawPayload([
			'kid' => 'kid-test-1',
			'lic_id' => 101,
			'exp' => '9999999999',
		], $secretKey);
		self::assertNull($signer->verifyLease($stringExpToken, $publicKeyB64, $now));

		// Malformed token rejected
		self::assertNull($signer->verifyLease('not-a-valid-token', $publicKeyB64, $now));
		self::assertNull($signer->verifyLease($payloadB64.'.', $publicKeyB64, $now));
	}
}
