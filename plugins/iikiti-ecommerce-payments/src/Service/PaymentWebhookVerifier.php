<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Service;

/**
 * Verifies raw-body HMAC-SHA256 payment webhook signatures in constant time,
 * supports dual-secret rotation (string|list<string>), and enforces a strict
 * timestamp replay window (default ±5 minutes).
 */
final readonly class PaymentWebhookVerifier
{
	public const DEFAULT_TOLERANCE_SECONDS = 300;

	/**
	 * @param string|list<string> $signingSecrets
	 */
	public function verify(
		string $rawPayload,
		string $signatureHex,
		int $timestamp,
		#[\SensitiveParameter]
		string|array $signingSecrets,
		?int $now = null,
		int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
	): bool {
		$normalizedSig = strtolower(trim($signatureHex));
		if ('' === $normalizedSig || $timestamp <= 0 || $toleranceSeconds < 0) {
			return false;
		}

		$current = $now ?? time();
		if (abs($current - $timestamp) > $toleranceSeconds) {
			return false;
		}

		$secrets = is_array($signingSecrets) ? $signingSecrets : [$signingSecrets];
		foreach ($secrets as $secret) {
			if ('' === trim($secret)) {
				continue;
			}
			$expected = hash_hmac('sha256', $timestamp.'.'.$rawPayload, $secret);
			if (hash_equals($expected, $normalizedSig)) {
				return true;
			}
		}

		return false;
	}
}
