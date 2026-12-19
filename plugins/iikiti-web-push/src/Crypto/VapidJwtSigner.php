<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Crypto;

use iikiti\CMS\Url\UriHelper;

/**
 * RFC 8292 VAPID ES256 JWT signer using native PHP 8.5 OpenSSL.
 */
final class VapidJwtSigner
{
	public const int MAX_TTL_SECONDS = 43200; // 12 hours

	/**
	 * Builds the Authorization header value for a push request.
	 */
	public function signAuthorizationHeader(
		string $endpoint,
		string $subject,
		string $publicKeyBase64Url,
		#[\SensitiveParameter]
		string $privateKeyPem,
		int $ttlSeconds = self::MAX_TTL_SECONDS,
		?int $now = null,
		bool $allowHttp = false,
	): string {
		$allowedSchemes = $allowHttp ? ['https', 'http'] : ['https'];
		$origin = UriHelper::extractOrigin($endpoint, $allowedSchemes);
		if (null === $origin) {
			throw new \InvalidArgumentException('Cannot derive VAPID audience origin from invalid push endpoint.');
		}

		$timestamp = $now ?? time();
		$exp = $timestamp + max(60, min(self::MAX_TTL_SECONDS, $ttlSeconds));

		$headerJson = json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_THROW_ON_ERROR);
		$claimsJson = json_encode([
			'aud' => $origin,
			'exp' => $exp,
			'sub' => $subject,
		], JSON_THROW_ON_ERROR);

		$signingInput = WebPushPayloadEncryptor::base64UrlEncode($headerJson).
			'.'.
			WebPushPayloadEncryptor::base64UrlEncode($claimsJson);

		$privateKey = openssl_pkey_get_private($privateKeyPem);
		if (false === $privateKey) {
			throw new \InvalidArgumentException('Invalid VAPID EC private key PEM.');
		}

		$derSignature = '';
		if (!openssl_sign($signingInput, $derSignature, $privateKey, OPENSSL_ALGO_SHA256)) {
			throw new \RuntimeException('Failed to sign VAPID JWT.');
		}

		$rawSignature = self::derToP1363($derSignature, 32);
		$jwt = $signingInput.'.'.WebPushPayloadEncryptor::base64UrlEncode($rawSignature);

		return sprintf('vapid t=%s, k=%s', $jwt, $publicKeyBase64Url);
	}

	/**
	 * Converts an ASN.1 DER ECDSA signature to fixed-length IEEE P1363 (r || s).
	 */
	public static function derToP1363(string $der, int $partLength = 32): string
	{
		$offset = 0;
		$len = strlen($der);
		if ($len < 8 || "\x30" !== $der[$offset++]) {
			throw new \UnexpectedValueException('Invalid ASN.1 DER ECDSA signature header.');
		}

		$seqLen = ord($der[$offset++]);
		if (0 !== ($seqLen & 0x80)) {
			$lenBytes = $seqLen & 0x7F;
			if ($offset + $lenBytes > $len) {
				throw new \UnexpectedValueException('Truncated ASN.1 DER sequence length.');
			}
			$offset += $lenBytes;
		}

		$r = self::readDerInteger($der, $offset, $partLength);
		$s = self::readDerInteger($der, $offset, $partLength);

		return $r.$s;
	}

	private static function readDerInteger(string $der, int &$offset, int $partLength): string
	{
		$total = strlen($der);
		if ($offset + 2 > $total || "\x02" !== $der[$offset++]) {
			throw new \UnexpectedValueException('Invalid ASN.1 DER INTEGER tag.');
		}
		$intLen = ord($der[$offset++]);
		if ($offset + $intLen > $total) {
			throw new \UnexpectedValueException('Truncated ASN.1 DER INTEGER value.');
		}
		$bytes = substr($der, $offset, $intLen);
		$offset += $intLen;

		// Strip leading zero sign byte(s) and left-pad to fixed coordinate length.
		$bytes = ltrim($bytes, "\x00");
		if (strlen($bytes) > $partLength) {
			throw new \UnexpectedValueException('ASN.1 DER INTEGER exceeds expected coordinate size.');
		}

		return str_pad($bytes, $partLength, "\x00", STR_PAD_LEFT);
	}
}
