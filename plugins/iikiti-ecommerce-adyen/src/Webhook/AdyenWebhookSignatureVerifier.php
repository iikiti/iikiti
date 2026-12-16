<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAdyen\Webhook;

use iikiti\Extension\EcommercePayments\Contract\WebhookSignatureVerifierInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class AdyenWebhookSignatureVerifier implements WebhookSignatureVerifierInterface
{
	private const REPLAY_TOLERANCE_SECONDS = 300;

	#[\Override]
	public function getGatewayCode(): string
	{
		return 'adyen';
	}

	#[\Override]
	public function verifyRequest(Request $request, #[\SensitiveParameter] array $signingSecrets, ?int $now = null): bool
	{
		if ([] === $signingSecrets) {
			return false;
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !is_array($payload['notificationItems'] ?? null) || [] === $payload['notificationItems']) {
			return false;
		}

		// Fail closed: EVERY NotificationRequestItem in the batch must pass HMAC-SHA256 verification.
		foreach ($payload['notificationItems'] as $wrapper) {
			if (!is_array($wrapper) || !is_array($wrapper['NotificationRequestItem'] ?? null)) {
				return false;
			}
			$item = $wrapper['NotificationRequestItem'];
			if (isset($item['eventDate'])) {
				if (!is_string($item['eventDate'])) {
					return false;
				}
				$eventTs = strtotime($item['eventDate']);
				$nowTs = $now ?? time();
				if (false === $eventTs || abs($nowTs - $eventTs) > self::REPLAY_TOLERANCE_SECONDS) {
					return false;
				}
			}
			$provided = is_array($item['additionalData'] ?? null) && is_string($item['additionalData']['hmacSignature'] ?? null) ?
				$item['additionalData']['hmacSignature'] :
				'';
			if ('' === $provided) {
				return false;
			}

			$itemValid = false;
			foreach ($signingSecrets as $secret) {
				if ('' === $secret) {
					continue;
				}
				$expected = self::calculateNotificationHmac($secret, $item);
				if (null !== $expected && hash_equals($expected, $provided)) {
					$itemValid = true;
					break;
				}
			}
			if (!$itemValid) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Computes Adyen's canonical NotificationRequestItem HMAC-SHA256 signature.
	 *
	 * @param array<string, mixed> $item
	 */
	public static function calculateNotificationHmac(#[\SensitiveParameter] string $hexKey, array $item): ?string
	{
		if (1 !== preg_match('/^[0-9a-fA-F]+$/', $hexKey) || 0 !== strlen($hexKey) % 2) {
			return null;
		}
		$binaryKey = hex2bin($hexKey);
		if (false === $binaryKey) {
			return null;
		}

		$amount = is_array($item['amount'] ?? null) ? $item['amount'] : [];
		$rawSuccess = $item['success'] ?? '';
		$successStr = is_bool($rawSuccess) ? ($rawSuccess ? 'true' : 'false') : (string) $rawSuccess;
		$parts = [
			self::escapeValue((string) ($item['pspReference'] ?? '')),
			self::escapeValue((string) ($item['originalReference'] ?? '')),
			self::escapeValue((string) ($item['merchantAccountCode'] ?? '')),
			self::escapeValue((string) ($item['merchantReference'] ?? '')),
			self::escapeValue((string) ($amount['value'] ?? '')),
			self::escapeValue((string) ($amount['currency'] ?? '')),
			self::escapeValue((string) ($item['eventCode'] ?? '')),
			self::escapeValue($successStr),
		];

		return base64_encode(hash_hmac('sha256', implode(':', $parts), $binaryKey, true));
	}

	private static function escapeValue(string $value): string
	{
		return str_replace(['\\', ':'], ['\\\\', '\\:'], $value);
	}
}
