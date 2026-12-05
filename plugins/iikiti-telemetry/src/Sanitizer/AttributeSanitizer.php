<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Sanitizer;

/**
 * Shared cardinality and PII guard for OTLP attributes and anonymous contributor payloads.
 */
final class AttributeSanitizer
{
	public const string VALUE_PATTERN = '/^[a-zA-Z0-9_.:-]{1,32}$/';
	public const string KEY_PATTERN = '/^[a-z][a-z0-9_]{0,47}$/';
	public const int MAX_CONTRIBUTOR_KEYS = 20;
	/** @var list<string> */
	private const array STANDARD_METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'CONNECT', 'OPTIONS', 'TRACE', 'PATCH'];

	public function normalizeHttpMethod(string $method): string
	{
		$upper = strtoupper(trim($method));

		return in_array($upper, self::STANDARD_METHODS, true) ? $upper : '_OTHER';
	}

	/**
	 * @param array<string,int|float|bool|string> $attributes
	 * @param list<string>                        $allowedKeys
	 *
	 * @return array<non-empty-string,int|float|bool|string>
	 */
	public function sanitizeAttributes(array $attributes, array $allowedKeys): array
	{
		$allowed = array_flip($allowedKeys);
		$sanitized = [];

		foreach ($attributes as $key => $value) {
			if ('' === $key || !isset($allowed[$key])) {
				continue;
			}
			$clean = $this->sanitizeScalar($value);
			if (null !== $clean) {
				$sanitized[$key] = $clean;
			}
		}

		return $sanitized;
	}

	/**
	 * @param array<mixed> $payload
	 *
	 * @return array<string,int|float|bool|string>
	 */
	public function sanitizeContributorPayload(array $payload): array
	{
		$sanitized = [];
		$count = 0;

		foreach ($payload as $key => $value) {
			if (!is_string($key) || 1 !== preg_match(self::KEY_PATTERN, $key)) {
				continue;
			}
			if (is_array($value) || is_object($value) || null === $value) {
				continue;
			}
			$clean = $this->sanitizeScalar($value);
			if (null === $clean) {
				continue;
			}

			$sanitized[$key] = $clean;
			if (++$count >= self::MAX_CONTRIBUTOR_KEYS) {
				break;
			}
		}

		return $sanitized;
	}

	public function sanitizeScalar(mixed $value): int|float|bool|string|null
	{
		if (is_int($value) || is_bool($value)) {
			return $value;
		}
		if (is_float($value)) {
			return is_finite($value) ? $value : null;
		}
		if (!is_string($value)) {
			return null;
		}

		if (false !== filter_var($value, \FILTER_VALIDATE_IP)) {
			return '_invalid';
		}

		if (1 !== preg_match(self::VALUE_PATTERN, $value)) {
			return '_invalid';
		}

		return $value;
	}
}
