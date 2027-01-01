<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Transport;

/**
 * Domain-separated Ed25519 canonical request/envelope signer and verifier for
 * Control Plane <-> Remote Site Runtime communication.
 */
final class SignedEnvelopeCodec
{
	public const string DOMAIN_SEPARATOR = 'iikiti-cp-envelope-v1:';
	public const int DEFAULT_MAX_SKEW_SECONDS = 60;

	public const string HEADER_SIGNATURE = 'X-Iikiti-Cp-Signature';
	public const string HEADER_TIMESTAMP = 'X-Iikiti-Cp-Timestamp';
	public const string HEADER_NONCE = 'X-Iikiti-Cp-Nonce';
	public const string HEADER_SENDER_ID = 'X-Iikiti-Cp-Sender';
	public const string HEADER_AUDIENCE_ID = 'X-Iikiti-Cp-Audience';
	public const string HEADER_KEY_ID = 'X-Iikiti-Cp-Kid';

	private const string SAFE_HEADER_TOKEN_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D';

	/**
	 * Canonicalizes a raw query string by splitting on `&` and sorting raw
	 * RFC 3986 `(key, value)` pairs without PHP's `parse_str()` mangling.
	 */
	public function canonicalizeQueryString(string $rawQuery): string
	{
		$trimmed = ltrim($rawQuery, '?');
		if ('' === $trimmed) {
			return '';
		}

		$pairs = [];
		foreach (explode('&', $trimmed) as $segment) {
			if ('' === $segment) {
				continue;
			}
			$eqPos = strpos($segment, '=');
			if (false === $eqPos) {
				$rawKey = rawurldecode($segment);
				$rawValue = '';
			} else {
				$rawKey = rawurldecode(substr($segment, 0, $eqPos));
				$rawValue = rawurldecode(substr($segment, $eqPos + 1));
			}
			$pairs[] = rawurlencode($rawKey).'='.rawurlencode($rawValue);
		}

		sort($pairs, SORT_STRING);

		return implode('&', $pairs);
	}

	public function buildCanonicalString(
		string $method,
		string $path,
		string $rawQueryString,
		string $body,
		int $timestamp,
		string $nonce,
		string $senderId,
		string $audienceId,
		string $kid,
	): string {
		if (
			1 !== preg_match(self::SAFE_HEADER_TOKEN_PATTERN, $nonce) ||
			1 !== preg_match(self::SAFE_HEADER_TOKEN_PATTERN, $senderId) ||
			1 !== preg_match(self::SAFE_HEADER_TOKEN_PATTERN, $audienceId) ||
			1 !== preg_match(self::SAFE_HEADER_TOKEN_PATTERN, $kid)
		) {
			throw new \InvalidArgumentException('Envelope header tokens must not contain control characters or invalid delimiters.');
		}

		$canonicalQuery = $this->canonicalizeQueryString($rawQueryString);
		$bodyHash = hash('sha256', $body);

		return implode("\n", [
			self::DOMAIN_SEPARATOR,
			strtoupper($method),
			$path,
			$canonicalQuery,
			$bodyHash,
			(string) $timestamp,
			$nonce,
			$senderId,
			$audienceId,
			$kid,
		]);
	}

	/**
	 * @return array<string, string>
	 */
	public function signHeaders(
		string $method,
		string $path,
		string $rawQueryString,
		string $body,
		string $senderId,
		string $audienceId,
		string $kid,
		#[\SensitiveParameter]
		string $ed25519SecretKeyBase64,
		?int $timestamp = null,
		?string $nonce = null,
	): array {
		$secretKey = base64_decode($ed25519SecretKeyBase64, true);
		if (false === $secretKey || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen($secretKey)) {
			throw new \InvalidArgumentException('Invalid Ed25519 secret key for envelope signing.');
		}

		$ts = $timestamp ?? time();
		$resolvedNonce = $nonce ?? bin2hex(random_bytes(16));
		$canonical = $this->buildCanonicalString($method, $path, $rawQueryString, $body, $ts, $resolvedNonce, $senderId, $audienceId, $kid);
		try {
			$signature = sodium_crypto_sign_detached($canonical, $secretKey);

			return [
				self::HEADER_SIGNATURE => base64_encode($signature),
				self::HEADER_TIMESTAMP => (string) $ts,
				self::HEADER_NONCE => $resolvedNonce,
				self::HEADER_SENDER_ID => $senderId,
				self::HEADER_AUDIENCE_ID => $audienceId,
				self::HEADER_KEY_ID => $kid,
			];
		} finally {
			sodium_memzero($secretKey);
		}
	}

	/**
	 * @param array<string, string|null> $headers
	 */
	public function verify(
		string $method,
		string $path,
		string $rawQueryString,
		string $body,
		array $headers,
		string $expectedAudienceId,
		string $ed25519PublicKeyBase64,
		int $maxSkewSeconds = self::DEFAULT_MAX_SKEW_SECONDS,
		?int $now = null,
	): bool {
		$signatureB64 = $headers[self::HEADER_SIGNATURE] ?? null;
		$timestampStr = $headers[self::HEADER_TIMESTAMP] ?? null;
		$nonce = $headers[self::HEADER_NONCE] ?? null;
		$senderId = $headers[self::HEADER_SENDER_ID] ?? null;
		$audienceId = $headers[self::HEADER_AUDIENCE_ID] ?? null;
		$kid = $headers[self::HEADER_KEY_ID] ?? null;

		if (
			!is_string($signatureB64) || '' === $signatureB64 ||
			!is_string($timestampStr) || 1 !== preg_match('/^\d{9,12}$/', $timestampStr) ||
			!is_string($nonce) || strlen($nonce) < 16 || 1 !== preg_match(self::SAFE_HEADER_TOKEN_PATTERN, $nonce) ||
			!is_string($senderId) || 1 !== preg_match(self::SAFE_HEADER_TOKEN_PATTERN, $senderId) ||
			!is_string($audienceId) || 1 !== preg_match(self::SAFE_HEADER_TOKEN_PATTERN, $audienceId) ||
			!is_string($kid) || 1 !== preg_match(self::SAFE_HEADER_TOKEN_PATTERN, $kid)
		) {
			return false;
		}

		if (!hash_equals($expectedAudienceId, $audienceId)) {
			return false;
		}

		$timestamp = (int) $timestampStr;
		$currentTime = $now ?? time();
		if (abs($currentTime - $timestamp) > $maxSkewSeconds) {
			return false;
		}

		$signature = base64_decode($signatureB64, true);
		$publicKey = base64_decode($ed25519PublicKeyBase64, true);
		if (
			false === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen($signature) ||
			false === $publicKey || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen($publicKey)
		) {
			return false;
		}

		$canonical = $this->buildCanonicalString($method, $path, $rawQueryString, $body, $timestamp, $nonce, $senderId, $audienceId, $kid);

		return sodium_crypto_sign_verify_detached($signature, $canonical, $publicKey);
	}
}
