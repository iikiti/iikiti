<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Security;

final class PipelinePayloadRedactor
{
	private const REDACTED = '[REDACTED]';

	/** @var list<string> */
	private const SENSITIVE_KEY_FRAGMENTS = [
		'password',
		'passwd',
		'secret',
		'token',
		'api_key',
		'apikey',
		'authorization',
		'cookie',
		'otp',
		'totp',
		'backup_code',
		'private_key',
		'credit_card',
		'card_number',
		'cvv',
		'ssn',
	];

	/**
	 * @param array<int|string, mixed> $payload
	 * @param list<string>             $sensitiveSockets
	 *
	 * @return array<int|string, mixed>
	 */
	public function redact(array $payload, array $sensitiveSockets = []): array
	{
		$result = [];
		foreach ($payload as $key => $value) {
			$keyStr = (string) $key;
			if (in_array($keyStr, $sensitiveSockets, true) || $this->isSensitiveKey($keyStr)) {
				$result[$key] = self::REDACTED;
				continue;
			}

			if (is_array($value)) {
				$result[$key] = $this->redact($value, $sensitiveSockets);
			} elseif (is_string($value) && strlen($value) > 2048) {
				$result[$key] = substr($value, 0, 2048) . '…[truncated]';
			} else {
				$result[$key] = $value;
			}
		}

		return $result;
	}

	private function isSensitiveKey(string $key): bool
	{
		$lower = strtolower($key);
		foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
			if (str_contains($lower, $fragment)) {
				return true;
			}
		}

		return false;
	}
}
