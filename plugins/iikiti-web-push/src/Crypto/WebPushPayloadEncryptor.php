<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Crypto;

/**
 * RFC 8291 (aes128gcm) Web Push payload encryption using native PHP 8.5 OpenSSL.
 */
final class WebPushPayloadEncryptor
{
	public const int MAX_PLAINTEXT_BYTES = 3800;
	public const int RECORD_SIZE = 4096;

	/** ASN.1 DER SubjectPublicKeyInfo prefix for an uncompressed P-256 (prime256v1) point. */
	private const string P256_SPKI_DER_PREFIX = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00";

	/**
	 * Validates that a base64url-encoded p256dh key decodes to a 65-byte uncompressed
	 * point on the NIST P-256 curve via OpenSSL SPKI parsing.
	 */
	public static function isValidP256PublicKey(string $p256dhBase64Url): bool
	{
		$raw = self::base64UrlDecode($p256dhBase64Url);
		if (null === $raw || 65 !== strlen($raw) || "\x04" !== $raw[0]) {
			return false;
		}

		$pem = self::rawPublicKeyToPem($raw);

		return false !== openssl_pkey_get_public($pem);
	}

	public static function isValidAuthSecret(string $authBase64Url): bool
	{
		$raw = self::base64UrlDecode($authBase64Url);

		return null !== $raw && 16 === strlen($raw);
	}

	/**
	 * Encrypts a UTF-8 plaintext payload for a Web Push subscription per RFC 8291.
	 *
	 * @return string Binary aes128gcm message body ready for HTTP POST
	 */
	public function encrypt(string $plaintext, string $p256dhBase64Url, #[\SensitiveParameter] string $authBase64Url): string
	{
		if (strlen($plaintext) > self::MAX_PLAINTEXT_BYTES) {
			throw new \InvalidArgumentException(sprintf('Web Push payload exceeds %d bytes.', self::MAX_PLAINTEXT_BYTES));
		}

		$uaPublicRaw = self::base64UrlDecode($p256dhBase64Url);
		if (null === $uaPublicRaw || 65 !== strlen($uaPublicRaw) || "\x04" !== $uaPublicRaw[0]) {
			throw new \InvalidArgumentException('Invalid subscriber p256dh public key.');
		}

		$authSecret = self::base64UrlDecode($authBase64Url);
		if (null === $authSecret || 16 !== strlen($authSecret)) {
			throw new \InvalidArgumentException('Invalid subscriber auth secret.');
		}

		$uaPublicKey = openssl_pkey_get_public(self::rawPublicKeyToPem($uaPublicRaw));
		if (false === $uaPublicKey) {
			throw new \InvalidArgumentException('Subscriber p256dh point is not a valid P-256 public key.');
		}

		$asKey = openssl_pkey_new([
			'curve_name' => 'prime256v1',
			'private_key_type' => OPENSSL_KEYTYPE_EC,
		]);
		if (false === $asKey) {
			throw new \RuntimeException('Failed to generate ephemeral P-256 keypair.');
		}

		$asDetails = openssl_pkey_get_details($asKey);
		if (!is_array($asDetails) || !isset($asDetails['ec']['x'], $asDetails['ec']['y'])) {
			throw new \RuntimeException('Failed to extract ephemeral P-256 public coordinates.');
		}

		$asPublicRaw = "\x04".
			str_pad((string) $asDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT).
			str_pad((string) $asDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);

		$sharedSecret = openssl_pkey_derive($uaPublicKey, $asKey);
		if (false === $sharedSecret || '' === $sharedSecret) {
			throw new \RuntimeException('Failed to derive ECDH shared secret.');
		}

		// openssl_pkey_derive() may strip leading 0x00 bytes; left-pad to fixed 32 bytes.
		$sharedSecret = str_pad($sharedSecret, 32, "\x00", STR_PAD_LEFT);
		$salt = random_bytes(16);
		$prkKey = '';
		$cek = '';
		$nonce = '';

		try {
			$prkKey = hash_hkdf('sha256', $sharedSecret, 32, "WebPush: info\x00".$uaPublicRaw.$asPublicRaw, $authSecret);
			$cek = hash_hkdf('sha256', $prkKey, 16, "Content-Encoding: aes128gcm\x00", $salt);
			$nonce = hash_hkdf('sha256', $prkKey, 12, "Content-Encoding: nonce\x00", $salt);

			// RFC 8188/8291 final-record delimiter byte (0x02).
			$paddedPlaintext = $plaintext."\x02";
			$tag = '';
			$ciphertext = openssl_encrypt($paddedPlaintext, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
			if (false === $ciphertext || 16 !== strlen($tag)) {
				throw new \RuntimeException('AES-128-GCM encryption failed.');
			}

			// 86-byte aes128gcm content-coding header: salt(16) || rs(4 BE) || idlen(1=65) || keyid(65)
			$header = $salt.pack('N', self::RECORD_SIZE)."\x41".$asPublicRaw;

			return $header.$ciphertext.$tag;
		} finally {
			sodium_memzero($sharedSecret);
			sodium_memzero($authSecret);
			if ('' !== $prkKey) {
				sodium_memzero($prkKey);
			}
			if ('' !== $cek) {
				sodium_memzero($cek);
			}
			if ('' !== $nonce) {
				sodium_memzero($nonce);
			}
		}
	}

	public static function rawPublicKeyToPem(string $raw65): string
	{
		$der = self::P256_SPKI_DER_PREFIX.$raw65;

		return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
	}

	public static function base64UrlEncode(string $bytes): string
	{
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}

	public static function base64UrlDecode(string $encoded): ?string
	{
		$trimmed = trim($encoded);
		if ('' === $trimmed || 1 !== preg_match('/^[A-Za-z0-9_-]+={0,2}$/D', $trimmed)) {
			return null;
		}
		$padded = strtr($trimmed, '-_', '+/');
		$rem = strlen($padded) % 4;
		if (0 !== $rem) {
			$padded .= str_repeat('=', 4 - $rem);
		}
		$decoded = base64_decode($padded, true);

		return false === $decoded ? null : $decoded;
	}
}
