<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\WebPush;

use iikiti\Extension\WebPush\Crypto\VapidJwtSigner;
use iikiti\Extension\WebPush\Crypto\VapidKeyManager;
use iikiti\Extension\WebPush\Crypto\WebPushPayloadEncryptor;
use PHPUnit\Framework\TestCase;

final class WebPushCryptoTest extends TestCase
{
	public function testEncryptDecryptRoundTripMatchesRfc8291Aes128Gcm(): void
	{
		// Generate a simulated subscriber (UA) P-256 keypair and 16-byte auth secret.
		$uaKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
		self::assertNotFalse($uaKey);
		$uaDetails = openssl_pkey_get_details($uaKey);
		self::assertIsArray($uaDetails);
		$uaPublicRaw = "\x04".
			str_pad((string) $uaDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT).
			str_pad((string) $uaDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);
		$p256dh = WebPushPayloadEncryptor::base64UrlEncode($uaPublicRaw);
		$authSecret = random_bytes(16);
		$auth = WebPushPayloadEncryptor::base64UrlEncode($authSecret);

		self::assertTrue(WebPushPayloadEncryptor::isValidP256PublicKey($p256dh));
		self::assertTrue(WebPushPayloadEncryptor::isValidAuthSecret($auth));

		$plaintext = '{"title":"Hello","body":"World"}';
		$encryptor = new WebPushPayloadEncryptor();
		$wireBody = $encryptor->encrypt($plaintext, $p256dh, $auth);

		// Verify 86-byte aes128gcm header structure.
		self::assertGreaterThan(86 + 16, strlen($wireBody));
		$salt = substr($wireBody, 0, 16);
		$rsUnpacked = unpack('Nrs', substr($wireBody, 16, 4));
		self::assertSame(4096, $rsUnpacked['rs'] ?? null);
		self::assertSame(65, ord($wireBody[20]));
		$asPublicRaw = substr($wireBody, 21, 65);
		$ciphertextWithTag = substr($wireBody, 86);
		$ciphertext = substr($ciphertextWithTag, 0, -16);
		$tag = substr($ciphertextWithTag, -16);

		// Decrypt as the browser UA would.
		$asPublicKey = openssl_pkey_get_public(WebPushPayloadEncryptor::rawPublicKeyToPem($asPublicRaw));
		self::assertNotFalse($asPublicKey);
		$sharedSecret = openssl_pkey_derive($asPublicKey, $uaKey);
		self::assertNotFalse($sharedSecret);
		$sharedSecret = str_pad($sharedSecret, 32, "\x00", STR_PAD_LEFT);

		$prkKey = hash_hkdf('sha256', $sharedSecret, 32, "WebPush: info\x00".$uaPublicRaw.$asPublicRaw, $authSecret);
		$cek = hash_hkdf('sha256', $prkKey, 16, "Content-Encoding: aes128gcm\x00", $salt);
		$nonce = hash_hkdf('sha256', $prkKey, 12, "Content-Encoding: nonce\x00", $salt);

		$decrypted = openssl_decrypt($ciphertext, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
		self::assertSame($plaintext."\x02", $decrypted);
	}

	public function testRejectsInvalidOrOffCurveP256dhKey(): void
	{
		self::assertFalse(WebPushPayloadEncryptor::isValidP256PublicKey(''));
		self::assertFalse(WebPushPayloadEncryptor::isValidP256PublicKey(WebPushPayloadEncryptor::base64UrlEncode(str_repeat("\x04", 65))));
		self::assertFalse(WebPushPayloadEncryptor::isValidAuthSecret(WebPushPayloadEncryptor::base64UrlEncode('short')));
	}

	public function testRejectsOversizedPlaintext(): void
	{
		$kp = VapidKeyManager::createKeypair();
		$encryptor = new WebPushPayloadEncryptor();
		$this->expectException(\InvalidArgumentException::class);
		$encryptor->encrypt(str_repeat('a', WebPushPayloadEncryptor::MAX_PLAINTEXT_BYTES + 1), $kp['publicKeyBase64Url'], WebPushPayloadEncryptor::base64UrlEncode(random_bytes(16)));
	}

	public function testVapidJwtSignsAndProducesValidOriginAudience(): void
	{
		$kp = VapidKeyManager::createKeypair();
		$signer = new VapidJwtSigner();
		$header = $signer->signAuthorizationHeader(
			endpoint: 'https://fcm.googleapis.com/fcm/send/abc123',
			subject: 'mailto:admin@example.com',
			publicKeyBase64Url: $kp['publicKeyBase64Url'],
			privateKeyPem: $kp['privatePem'],
			ttlSeconds: 3600,
			now: 1700000000,
		);

		self::assertStringStartsWith('vapid t=', $header);
		self::assertStringContainsString(', k='.$kp['publicKeyBase64Url'], $header);

		preg_match('/^vapid t=([^,]+), k=/', $header, $matches);
		$jwt = $matches[1] ?? '';
		$parts = explode('.', $jwt);
		self::assertCount(3, $parts);

		$claimsJson = WebPushPayloadEncryptor::base64UrlDecode($parts[1]);
		self::assertNotNull($claimsJson);
		$claims = json_decode($claimsJson, true, 16, JSON_THROW_ON_ERROR);
		self::assertSame('https://fcm.googleapis.com', $claims['aud']);
		self::assertSame(1700003600, $claims['exp']);
		self::assertSame('mailto:admin@example.com', $claims['sub']);

		$sigRaw = WebPushPayloadEncryptor::base64UrlDecode($parts[2]);
		self::assertNotNull($sigRaw);
		self::assertSame(64, strlen($sigRaw));
	}

	public function testVapidSubjectValidation(): void
	{
		self::assertTrue(VapidKeyManager::isValidSubject('mailto:ops@example.com'));
		self::assertTrue(VapidKeyManager::isValidSubject('https://example.com/contact'));
		self::assertFalse(VapidKeyManager::isValidSubject('http://example.com'));
		self::assertFalse(VapidKeyManager::isValidSubject('mailto:not-an-email'));
		self::assertFalse(VapidKeyManager::isValidSubject('javascript:alert(1)'));
	}
}
