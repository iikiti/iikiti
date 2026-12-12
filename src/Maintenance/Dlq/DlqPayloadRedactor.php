<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Dlq;

/**
 * Redacts sensitive keys and bounds payload previews for DLQ inspection.
 */
final class DlqPayloadRedactor
{
	private const int MAX_PREVIEW_BYTES = 16384;
	private const int MAX_DEPTH = 6;
	private const string REDACTED = '[REDACTED]';

	/** @var list<string> */
	private const SENSITIVE_KEY_FRAGMENTS = [
		'password',
		'passwd',
		'passphrase',
		'secret',
		'token',
		'apikey',
		'authorization',
		'bearer',
		'jwt',
		'cookie',
		'credential',
		'privatekey',
		'signingkey',
		'encryptionkey',
		'dsn',
		'signature',
	];

	/**
	 * @return array{data:mixed,truncated:bool}
	 */
	public function redactMessage(object $message): array
	{
		$normalized = $this->normalizeValue($message, 0);
		$encoded = json_encode($normalized, JSON_PARTIAL_OUTPUT_ON_ERROR);
		if (\is_string($encoded) && strlen($encoded) > self::MAX_PREVIEW_BYTES) {
			return [
				'data' => substr($encoded, 0, self::MAX_PREVIEW_BYTES).'… [truncated]',
				'truncated' => true,
			];
		}

		return [
			'data' => $normalized,
			'truncated' => false,
		];
	}

	public function redactErrorMessage(string $message, int $maxLength = 1000): string
	{
		// Strip embedded credentials in URLs/DSNs such as postgres://user:pass@host
		$redacted = preg_replace('~([a-z][a-z0-9+.-]*://[^/\s:@]+):[^/\s@]+@~i', '$1:'.self::REDACTED.'@', $message) ?? $message;
		$redacted = preg_replace('#((?:Bearer|Basic)\s+)[A-Za-z0-9._~+/=-]+#i', '$1'.self::REDACTED, $redacted) ?? $redacted;
		$redacted = preg_replace('#([?&](?:api_?key|access_?token|token|secret|password)=)[^&\s]+#i', '$1'.self::REDACTED, $redacted) ?? $redacted;

		if (mb_strlen($redacted) > $maxLength) {
			return mb_substr($redacted, 0, $maxLength).'…';
		}

		return $redacted;
	}

	private function normalizeValue(mixed $value, int $depth): mixed
	{
		if ($depth >= self::MAX_DEPTH) {
			return '[max depth]';
		}

		if (null === $value || \is_bool($value) || \is_int($value) || \is_float($value)) {
			return $value;
		}

		if (\is_string($value)) {
			return $this->redactErrorMessage($value, 2000);
		}

		if ($value instanceof \DateTimeInterface) {
			return $value->format(\DateTimeInterface::ATOM);
		}

		if ($value instanceof \BackedEnum) {
			return $value->value;
		}

		if ($value instanceof \UnitEnum) {
			return $value->name;
		}

		if (\is_array($value)) {
			$out = [];
			$count = 0;
			foreach ($value as $k => $v) {
				if (++$count > 100) {
					$out['__truncated__'] = true;
					break;
				}
				if (\is_string($k) && $this->isSensitiveKey($k)) {
					$out[$k] = self::REDACTED;
					continue;
				}
				$out[$k] = $this->normalizeValue($v, $depth + 1);
			}

			return $out;
		}

		if (\is_object($value)) {
			$out = ['__class' => $value::class];
			$ref = new \ReflectionObject($value);
			foreach ($ref->getProperties() as $prop) {
				$name = $prop->getName();
				if ($this->isSensitiveKey($name)) {
					$out[$name] = self::REDACTED;
					continue;
				}
				if (!$prop->isInitialized($value)) {
					$out[$name] = null;
					continue;
				}
				$out[$name] = $this->normalizeValue($prop->getValue($value), $depth + 1);
			}

			return $out;
		}

		return get_debug_type($value);
	}

	private function isSensitiveKey(string $key): bool
	{
		$normalized = str_replace(['-', '_'], '', strtolower($key));
		foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
			if (str_contains($normalized, $fragment)) {
				return true;
			}
		}

		return false;
	}
}
