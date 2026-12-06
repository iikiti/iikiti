<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Service;

/**
 * Standard Webhooks HMAC-SHA256 signer and verifier with dual-secret rotation
 * support plus `X-Iikiti-Event` header.
 */
final readonly class WebhookSigner
{
	public const SIGNATURE_VERSION = 'v1';
	public const USER_AGENT = 'iikiti-webhooks/1.0';
	public const DEFAULT_TOLERANCE_SECONDS = 300;

	/**
	 * Builds the Standard Webhooks headers for an outbound delivery.
	 *
	 * @param list<string> $secrets Current secret (and optional non-expired previous secret)
	 *
	 * @return array<string,string>
	 */
	public function buildHeaders(
		string $deliveryUuid,
		int $timestamp,
		string $rawBody,
		string $eventType,
		#[\SensitiveParameter]
		array $secrets,
	): array {
		if ([] === $secrets) {
			throw new \InvalidArgumentException('At least one signing secret is required.');
		}

		$signatures = [];
		foreach ($secrets as $secret) {
			$signatures[] = $this->signSingle($deliveryUuid, $timestamp, $rawBody, $secret);
		}

		return [
			'Content-Type' => 'application/json; charset=utf-8',
			'User-Agent' => self::USER_AGENT,
			'webhook-id' => $deliveryUuid,
			'webhook-timestamp' => (string) $timestamp,
			'webhook-signature' => implode(' ', $signatures),
			'X-Iikiti-Event' => $eventType,
		];
	}

	/**
	 * Verifies a Standard Webhooks signature header against a secret and timestamp tolerance.
	 */
	public function verify(
		string $rawBody,
		string $webhookId,
		string $webhookTimestamp,
		string $signatureHeader,
		#[\SensitiveParameter]
		string $secret,
		int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
		?int $now = null,
	): bool {
		if (!ctype_digit($webhookTimestamp)) {
			return false;
		}
		$ts = (int) $webhookTimestamp;
		$current = $now ?? time();
		if (abs($current - $ts) > max(0, $toleranceSeconds)) {
			return false;
		}

		$expected = $this->signSingle($webhookId, $ts, $rawBody, $secret);
		$tokens = preg_split('/\s+/', trim($signatureHeader));
		if (!is_array($tokens)) {
			return false;
		}
		foreach ($tokens as $token) {
			if ('' !== $token && hash_equals($expected, $token)) {
				return true;
			}
		}

		return false;
	}

	private function signSingle(string $deliveryUuid, int $timestamp, string $rawBody, #[\SensitiveParameter] string $secret): string
	{
		$rawKey = $this->decodeSecretKey($secret);
		try {
			$signingInput = sprintf('%s.%d.%s', $deliveryUuid, $timestamp, $rawBody);
			$mac = hash_hmac('sha256', $signingInput, $rawKey, true);

			return self::SIGNATURE_VERSION.','.base64_encode($mac);
		} finally {
			sodium_memzero($rawKey);
		}
	}

	private function decodeSecretKey(#[\SensitiveParameter] string $secret): string
	{
		$encoded = str_starts_with($secret, WebhookSecretStore::SECRET_PREFIX) ?
			substr($secret, strlen(WebhookSecretStore::SECRET_PREFIX)) :
			$secret;

		$decoded = base64_decode($encoded, true);
		if (false === $decoded || '' === $decoded) {
			throw new \InvalidArgumentException('Invalid webhook signing secret encoding.');
		}

		return $decoded;
	}
}
