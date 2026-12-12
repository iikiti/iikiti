<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData;

use iikiti\CMS\Url\UriHelper;
use Uri\WhatWg\Url;

/**
 * Shared declarative field-schema validator and normalizer for built-in
 * JSON-LD providers, plugin providers, and Admin UI custom schema templates.
 */
final class StructuredDataFieldSchema
{
	public const ALLOWED_TYPES = [
		'text',
		'textarea',
		'url',
		'url_list',
		'date',
		'datetime',
		'number',
		'currency',
		'boolean',
		'select',
		'string_list',
		'repeater',
	];

	public const MAX_LIST_ITEMS = 50;
	public const MAX_TEXT_LENGTH = 500;
	public const MAX_TEXTAREA_LENGTH = 2000;
	public const MAX_URL_LENGTH = 2048;
	public const MAX_STRUCTURAL_DEPTH = 4;
	public const MAX_STRUCTURAL_KEYS = 60;

	/**
	 * Normalize and strictly validate a schema data payload against a declared
	 * field schema. Guarantees deterministic key order and idempotency:
	 * `normalize($schema, normalize($schema, $data)) === normalize($schema, $data)`.
	 *
	 * @param array<string, array<string, mixed>> $fieldSchema
	 * @param array<mixed>                        $data
	 *
	 * @return array<string, mixed>
	 */
	public static function normalize(array $fieldSchema, array $data, string $settingKey = 'iikiti_content_optimization_schema_data'): array
	{
		foreach (array_keys($data) as $field) {
			if (!is_string($field) || !array_key_exists($field, $fieldSchema)) {
				throw new \InvalidArgumentException(sprintf('Setting "%s" contains unsupported schema field "%s".', $settingKey, (string) $field));
			}
		}

		$normalized = [];
		foreach ($fieldSchema as $field => $definition) {
			if (!array_key_exists($field, $data)) {
				continue;
			}
			$raw = $data[$field];
			if (null === $raw || '' === $raw) {
				continue;
			}

			$value = self::normalizeFieldValue($settingKey, $field, $definition, $raw);
			if (null !== $value && '' !== $value && [] !== $value) {
				$normalized[$field] = $value;
			}
		}

		ksort($normalized);

		return $normalized;
	}

	/**
	 * Fail-safe structural normalization used when a schema type is not in the
	 * active catalog (e.g., deleted custom schema or deactivated plugin on an
	 * already-published page) so public rendering never fails closed to noindex.
	 *
	 * @param array<mixed> $data
	 *
	 * @return array<string, mixed>
	 */
	public static function normalizeStructural(array $data, int $depth = 0): array
	{
		if ($depth > self::MAX_STRUCTURAL_DEPTH) {
			return [];
		}

		$result = [];
		$count = 0;
		foreach ($data as $key => $value) {
			if ($count >= self::MAX_STRUCTURAL_KEYS) {
				break;
			}
			if (!is_string($key) || '' === $key || 1 !== preg_match('/^[a-zA-Z0-9_.-]{1,128}$/D', $key)) {
				continue;
			}
			$clean = self::normalizeStructuralValue($value, $depth + 1);
			if (null !== $clean && '' !== $clean && [] !== $clean) {
				$result[$key] = $clean;
				++$count;
			}
		}

		ksort($result);

		return $result;
	}

	/**
	 * Validate a Schema.org property name (supports up to 4-segment dot-notation
	 * like `offers.price`, rejecting `@*` and prototype-pollution keys).
	 */
	public static function isSafePropertyPath(string $path): bool
	{
		if (1 !== preg_match('/^[a-zA-Z][a-zA-Z0-9_]*(?:\.[a-zA-Z][a-zA-Z0-9_]*){0,3}$/D', $path)) {
			return false;
		}
		foreach (explode('.', $path) as $segment) {
			$lower = strtolower($segment);
			if (in_array($lower, ['constructor', 'prototype', '__proto__', 'proto', 'tostring', 'valueof'], true)) {
				return false;
			}
		}

		return true;
	}

	public static function isSafeSchemaTypeName(string $type): bool
	{
		return 1 === preg_match('/^[A-Z][A-Za-z0-9]{1,63}$/D', $type);
	}

	/**
	 * @param array<string, mixed> $definition
	 */
	private static function normalizeFieldValue(string $settingKey, string $field, array $definition, mixed $raw): mixed
	{
		$type = is_string($definition['type'] ?? null) ? $definition['type'] : 'text';
		$maxLength = is_int($definition['maxLength'] ?? null) ? $definition['maxLength'] : (
			'textarea' === $type ? self::MAX_TEXTAREA_LENGTH : ('url' === $type ? self::MAX_URL_LENGTH : self::MAX_TEXT_LENGTH)
		);

		return match ($type) {
			'text', 'textarea' => self::normalizeText($settingKey, $field, $raw, $maxLength),
			'url' => self::normalizeUrl($settingKey, $field, $raw),
			'date' => self::normalizeDate($settingKey, $field, $raw, allowTime: false),
			'datetime' => self::normalizeDate($settingKey, $field, $raw, allowTime: true),
			'number' => self::normalizeNumber($settingKey, $field, $raw, (bool) ($definition['allowNegative'] ?? false)),
			'currency' => self::normalizeCurrency($settingKey, $field, $raw),
			'boolean' => self::normalizeBoolean($settingKey, $field, $raw),
			'select' => self::normalizeSelect($settingKey, $field, $raw, $definition),
			'string_list' => self::normalizeStringList($settingKey, $field, $raw, $maxLength, false),
			'url_list' => self::normalizeStringList($settingKey, $field, $raw, self::MAX_URL_LENGTH, true),
			'repeater' => self::normalizeRepeater($settingKey, $field, $raw, $definition),
			default => throw new \InvalidArgumentException(sprintf('Setting "%s" field "%s" has unsupported type "%s".', $settingKey, $field, $type)),
		};
	}

	private static function normalizeText(string $settingKey, string $field, mixed $raw, int $maxLength): string
	{
		if (!is_string($raw)) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be a string.', $settingKey, $field));
		}
		if (1 !== preg_match('//u', $raw) || 1 === preg_match('/\p{Cc}/u', str_replace(["\n", "\r", "\t"], '', $raw))) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must contain valid UTF-8 text without control characters.', $settingKey, $field));
		}
		$value = trim($raw);
		$len = preg_match_all('/./us', $value);
		if (false === $len || $len > $maxLength) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must not exceed %d characters.', $settingKey, $field, $maxLength));
		}

		return $value;
	}

	private static function normalizeUrl(string $settingKey, string $field, mixed $raw): string
	{
		$value = self::normalizeText($settingKey, $field, $raw, self::MAX_URL_LENGTH);
		if ('' === $value) {
			return '';
		}
		if (1 === preg_match('/\s/u', $value) || str_contains($value, '\\') || 1 === preg_match('/%(?![A-F0-9]{2})/i', $value)) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be a well-formed URL.', $settingKey, $field));
		}
		if (str_starts_with($value, '/')) {
			if (!UriHelper::isSafeInternalPath($value)) {
				throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be an absolute HTTPS or root-relative URL.', $settingKey, $field));
			}

			return $value;
		}
		$parsed = Url::parse($value);
		if (
			null === $parsed ||
			'https' !== $parsed->getScheme() ||
			null !== $parsed->getUsername() ||
			null !== $parsed->getPassword() ||
			null === UriHelper::parseAbsoluteAuthorityUrl($value, ['https'], allowCredentials: false)
		) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be an absolute HTTPS or root-relative URL.', $settingKey, $field));
		}

		return $value;
	}

	private static function normalizeDate(string $settingKey, string $field, mixed $raw, bool $allowTime): string
	{
		$value = self::normalizeText($settingKey, $field, $raw, 64);
		if ('' === $value) {
			return '';
		}
		$pattern = $allowTime ?
			'/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})?)?$/D' :
			'/^\d{4}-\d{2}-\d{2}$/D';
		if (1 !== preg_match($pattern, $value)) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be a valid ISO-8601 date.', $settingKey, $field));
		}

		return $value;
	}

	private static function normalizeNumber(string $settingKey, string $field, mixed $raw, bool $allowNegative): string
	{
		if (is_int($raw) || is_float($raw)) {
			if (is_float($raw) && !is_finite($raw)) {
				throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be a finite number.', $settingKey, $field));
			}
			$str = (string) $raw;
		} elseif (is_string($raw)) {
			$str = trim($raw);
			if ('' === $str) {
				return '';
			}
		} else {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be numeric.', $settingKey, $field));
		}

		$pattern = $allowNegative ? '/^-?\d+(?:\.\d{1,6})?$/D' : '/^\d+(?:\.\d{1,6})?$/D';
		if (1 !== preg_match($pattern, $str)) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be a valid number.', $settingKey, $field));
		}
		$floatVal = (float) $str;
		if (!is_finite($floatVal) || (!$allowNegative && $floatVal < 0.0) || abs($floatVal) > 999_999_999.99) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" is out of range.', $settingKey, $field));
		}

		return $str;
	}

	private static function normalizeCurrency(string $settingKey, string $field, mixed $raw): string
	{
		$value = strtoupper(self::normalizeText($settingKey, $field, $raw, 3));
		if ('' === $value) {
			return '';
		}
		if (1 !== preg_match('/^[A-Z]{3}$/D', $value)) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be a 3-letter ISO-4217 currency code.', $settingKey, $field));
		}

		return $value;
	}

	private static function normalizeBoolean(string $settingKey, string $field, mixed $raw): bool
	{
		if (is_bool($raw)) {
			return $raw;
		}
		throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be a boolean.', $settingKey, $field));
	}

	/** @param array<string, mixed> $definition */
	private static function normalizeSelect(string $settingKey, string $field, mixed $raw, array $definition): string
	{
		$value = self::normalizeText($settingKey, $field, $raw, 128);
		if ('' === $value) {
			return '';
		}
		$options = is_array($definition['options'] ?? null) ? $definition['options'] : [];
		if (!array_key_exists($value, $options)) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" has an invalid option "%s".', $settingKey, $field, $value));
		}

		return $value;
	}

	/** @return list<string> */
	private static function normalizeStringList(string $settingKey, string $field, mixed $raw, int $maxLength, bool $asUrl): array
	{
		if (!is_array($raw) || !array_is_list($raw)) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be a list.', $settingKey, $field));
		}
		if (count($raw) > self::MAX_LIST_ITEMS) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must not exceed %d items.', $settingKey, $field, self::MAX_LIST_ITEMS));
		}
		$result = [];
		foreach ($raw as $item) {
			if (null === $item || '' === $item) {
				continue;
			}
			$clean = $asUrl ?
				self::normalizeUrl($settingKey, $field, $item) :
				self::normalizeText($settingKey, $field, $item, $maxLength);
			if ('' !== $clean) {
				$result[] = $clean;
			}
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $definition
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function normalizeRepeater(string $settingKey, string $field, mixed $raw, array $definition): array
	{
		if (!is_array($raw) || !array_is_list($raw)) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must be a list of items.', $settingKey, $field));
		}
		if (count($raw) > self::MAX_LIST_ITEMS) {
			throw new \InvalidArgumentException(sprintf('Setting "%s.%s" must not exceed %d items.', $settingKey, $field, self::MAX_LIST_ITEMS));
		}

		/** @var array<string, array<string, mixed>> $itemFields */
		$itemFields = is_array($definition['fields'] ?? null) ? $definition['fields'] : [];
		$result = [];
		foreach ($raw as $idx => $row) {
			if (!is_array($row)) {
				throw new \InvalidArgumentException(sprintf('Setting "%s.%s[%d]" must be an object.', $settingKey, $field, $idx));
			}
			$normalizedRow = self::normalize($itemFields, $row, sprintf('%s.%s[%d]', $settingKey, $field, $idx));
			if ([] === $normalizedRow) {
				continue;
			}
			foreach ($itemFields as $subKey => $subDef) {
				if (true === ($subDef['required'] ?? false) && !array_key_exists($subKey, $normalizedRow)) {
					throw new \InvalidArgumentException(sprintf('Setting "%s.%s[%d].%s" is required.', $settingKey, $field, $idx, $subKey));
				}
			}
			$result[] = $normalizedRow;
		}

		return $result;
	}

	private static function normalizeStructuralValue(mixed $value, int $depth): mixed
	{
		if ($depth > self::MAX_STRUCTURAL_DEPTH) {
			return null;
		}
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return is_float($value) && !is_finite($value) ? null : (string) $value;
		}
		if (is_string($value)) {
			if (1 !== preg_match('//u', $value)) {
				return null;
			}
			$clean = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '');
			if (mb_strlen($clean, 'UTF-8') > self::MAX_TEXTAREA_LENGTH) {
				$clean = mb_substr($clean, 0, self::MAX_TEXTAREA_LENGTH, 'UTF-8');
			}

			return $clean;
		}
		if (is_array($value)) {
			if (array_is_list($value)) {
				$list = [];
				foreach (array_slice($value, 0, self::MAX_LIST_ITEMS) as $item) {
					$clean = self::normalizeStructuralValue($item, $depth + 1);
					if (null !== $clean && '' !== $clean && [] !== $clean) {
						$list[] = $clean;
					}
				}

				return $list;
			}

			return self::normalizeStructural($value, $depth);
		}

		return null;
	}
}
