<?php

declare(strict_types=1);

namespace iikiti\CMS\Webhook;

/**
 * Standard Webhooks HMAC-SHA256 signer (https://www.standardwebhooks.com/).
 */
final readonly class StandardWebhookSigner
{
	/**
	 * @return array{webhook-id:string,webhook-timestamp:string,webhook-signature:string}
	 */
	public function signHeaders(string $payload, string $secret, ?string $messageId = null, ?int $timestamp = null): array
	{
		$msgId = $messageId ?? 'msg_'.bin2hex(random_bytes(16));
		$ts = (string) ($timestamp ?? time());
		$decoded = str_starts_with($secret, 'whsec_') ? base64_decode(substr($secret, 6), true) : false;
		$key = is_string($decoded) && '' !== $decoded ? $decoded : $secret;
		$signature = base64_encode(hash_hmac('sha256', sprintf('%s.%s.%s', $msgId, $ts, $payload), $key, true));

		return [
			'webhook-id' => $msgId,
			'webhook-timestamp' => $ts,
			'webhook-signature' => 'v1,'.$signature,
		];
	}
}
