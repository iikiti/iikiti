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
	 * @param array<string, mixed> $payload
	 * @param list<string>         $sensitiveSockets
	 *
	 * @return array<string, mixed>
	 */
	public function redact(array $payload, array $sensitiveSockets = []): array
	{
		$result = [];
		foreach ($payload as $key => $value) {
			if (in_array($key, $sensitiveSockets, true) || $this->isSensitiveKey($key)) {
				$result[$key] = self::REDACTED;
				continue;
			}

			$result[$key] = $this->redactValue($value, $sensitiveSockets);
		}

		return $result;
	}

	/**
	 * @param list<string> $sensitiveSockets
	 */
	private function redactValue(mixed $value, array $sensitiveSockets): mixed
	{
		if (is_array($value)) {
			$out = [];
			foreach ($value as $k => $v) {
				$keyStr = (string) $k;
				if (in_array($keyStr, $sensitiveSockets, true) || $this->isSensitiveKey($keyStr)) {
					$out[$k] = self::REDACTED;
				} else {
					$out[$k] = $this->redactValue($v, $sensitiveSockets);
				}
			}

			return $out;
		}

		if (is_string($value) && strlen($value) > 2048) {
			return substr($value, 0, 2048).'…[truncated]';
		}

		return $value;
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
