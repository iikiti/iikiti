<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Vocabulary;

use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;

/**
 * Strict typed validator for Schema.org and Google extension property values
 * (phone, email, ISO 8601 date/datetime/time/duration, currency, country,
 * language, URL, numeric, boolean, enumeration, and bounded nested objects).
 */
final readonly class SchemaPropertyValidator
{
	public const MAX_DEPTH = 6;
	public const MAX_KEYS = 60;

	public function __construct(
		private SchemaVocabularyRegistry $vocabulary,
	) {
	}

	/**
	 * @param array<string, mixed> $properties
	 *
	 * @return array{normalized: array<string, mixed>, errors: list<string>, warnings: list<string>}
	 */
	public function validate(string $type, array $properties, int $depth = 0): array
	{
		$errors = [];
		$warnings = [];
		$normalized = [];

		if ($depth > self::MAX_DEPTH) {
			return ['normalized' => [], 'errors' => ['Schema nesting exceeds maximum depth of '.self::MAX_DEPTH.'.'], 'warnings' => []];
		}

		if (!$this->vocabulary->hasType($type)) {
			return ['normalized' => [], 'errors' => [sprintf('Unknown Schema.org or Google type "%s".', $type)], 'warnings' => []];
		}

		if (count($properties) > self::MAX_KEYS) {
			$errors[] = sprintf('Schema object "%s" exceeds maximum of %d properties.', $type, self::MAX_KEYS);
			$properties = array_slice($properties, 0, self::MAX_KEYS, true);
		}

		$allowedProps = $this->vocabulary->getPropertiesForType($type);

		foreach ($properties as $propName => $value) {
			if (in_array($propName, ['@type', '@id'], true)) {
				continue;
			}
			if (null === $value || '' === $value || [] === $value) {
				continue;
			}
			if (!isset($allowedProps[$propName])) {
				if (str_starts_with($propName, '@') || str_starts_with($propName, '__')) {
					$errors[] = sprintf('Property "%s" is not allowed.', $propName);
					continue;
				}
				$warnings[] = sprintf('Property "%s" is not a standard property of "%s".', $propName, $type);
				if (is_scalar($value)) {
					$normalized[$propName] = is_string($value) ? mb_substr(trim($value), 0, 2000) : $value;
				}
				continue;
			}

			$meta = $allowedProps[$propName];
			$validated = $this->validateValue($propName, $value, $meta['ranges'], $meta['formatHint'], $depth, $errors, $warnings);
			if (null !== $validated && '' !== $validated && [] !== $validated) {
				$normalized[$propName] = $validated;
			}
		}

		foreach ($allowedProps as $propName => $meta) {
			if ($meta['googleRequired'] && !array_key_exists($propName, $normalized)) {
				$warnings[] = sprintf('Google recommends/requires property "%s" for "%s".', $propName, $type);
			}
		}

		return ['normalized' => $normalized, 'errors' => $errors, 'warnings' => $warnings];
	}

	/**
	 * @param list<string> $ranges
	 * @param list<string> $errors
	 * @param list<string> $warnings
	 */
	private function validateValue(
		string $propName,
		mixed $value,
		array $ranges,
		?string $formatHint,
		int $depth,
		array &$errors,
		array &$warnings,
	): mixed {
		// Allow dynamic variable tokens through save-time validation.
		if (is_string($value) && str_contains($value, '{{')) {
			if (1 === preg_match(DynamicVariableResolver::TOKEN_PATTERN, $value)) {
				return trim($value);
			}
			$errors[] = sprintf('Property "%s" contains a malformed dynamic variable token.', $propName);

			return null;
		}

		if (is_array($value)) {
			if (array_is_list($value)) {
				$list = [];
				foreach (array_slice($value, 0, 50) as $item) {
					$v = $this->validateValue($propName, $item, $ranges, $formatHint, $depth, $errors, $warnings);
					if (null !== $v && '' !== $v && [] !== $v) {
						$list[] = $v;
					}
				}

				return $list;
			}

			$nestedType = is_string($value['@type'] ?? null) ? $value['@type'] : ($ranges[0] ?? 'Thing');
			$nested = $this->validate($nestedType, $value, $depth + 1);
			foreach ($nested['errors'] as $e) {
				$errors[] = $propName.'.'.$e;
			}
			foreach ($nested['warnings'] as $w) {
				$warnings[] = $propName.'.'.$w;
			}

			return [] !== $nested['normalized'] ? ['@type' => $this->vocabulary->resolveBaseType($nestedType), ...$nested['normalized']] : [];
		}

		if (in_array('Boolean', $ranges, true) && is_bool($value)) {
			return $value;
		}

		if ((in_array('Number', $ranges, true) || in_array('Float', $ranges, true) || in_array('Integer', $ranges, true)) && is_numeric($value)) {
			return in_array('Integer', $ranges, true) && !in_array('Float', $ranges, true) && !in_array('Number', $ranges, true)
				? (int) $value
				: (float) $value;
		}

		if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
			$errors[] = sprintf('Property "%s" has an unsupported value type.', $propName);

			return null;
		}

		$str = trim((string) $value);
		if ('' === $str) {
			return null;
		}

		return match ($formatHint) {
			'phone' => $this->validatePhone($propName, $str, $errors),
			'email' => $this->validateEmail($propName, $str, $errors),
			'date' => $this->validateDate($propName, $str, $errors),
			'datetime' => $this->validateDateTime($propName, $str, $errors),
			'time' => $this->validateTime($propName, $str, $errors),
			'duration' => $this->validateDuration($propName, $str, $errors),
			'currency' => $this->validateCurrency($propName, $str, $errors),
			'country' => $this->validateCountry($propName, $str, $errors),
			'language' => $this->validateLanguage($propName, $str, $errors),
			'url' => $this->validateUrl($propName, $str, $ranges, $errors),
			default => $this->validateEnumerationOrText($propName, $str, $ranges, $errors),
		};
	}

	/** @param list<string> $errors */
	private function validatePhone(string $propName, string $val, array &$errors): ?string
	{
		$digits = preg_replace('/[^0-9]/', '', $val) ?? '';
		if (1 !== preg_match('/^\+?[0-9\s().-]{7,24}$/', $val) || strlen($digits) < 7 || strlen($digits) > 15) {
			$errors[] = sprintf('Property "%s" must be a valid phone number (e.g. +1-555-123-4567).', $propName);

			return null;
		}

		return $val;
	}

	/** @param list<string> $errors */
	private function validateEmail(string $propName, string $val, array &$errors): ?string
	{
		if (false === filter_var($val, FILTER_VALIDATE_EMAIL)) {
			$errors[] = sprintf('Property "%s" must be a valid email address.', $propName);

			return null;
		}

		return $val;
	}

	/** @param list<string> $errors */
	private function validateDate(string $propName, string $val, array &$errors): ?string
	{
		if (1 === preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $val, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
			return $val;
		}
		if (1 === preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:\d{2})$/', $val)) {
			return $val;
		}
		$errors[] = sprintf('Property "%s" must be a valid ISO 8601 date (YYYY-MM-DD).', $propName);

		return null;
	}

	/** @param list<string> $errors */
	private function validateDateTime(string $propName, string $val, array &$errors): ?string
	{
		if (1 === preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})?)?$/', $val, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
			return $val;
		}
		$errors[] = sprintf('Property "%s" must be a valid ISO 8601 date/time (e.g. 2026-12-12T10:00:00Z).', $propName);

		return null;
	}

	/** @param list<string> $errors */
	private function validateTime(string $propName, string $val, array &$errors): ?string
	{
		if (1 !== preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $val)) {
			$errors[] = sprintf('Property "%s" must be a valid 24-hour time (HH:MM).', $propName);

			return null;
		}

		return $val;
	}

	/** @param list<string> $errors */
	private function validateDuration(string $propName, string $val, array &$errors): ?string
	{
		if (1 !== preg_match('/^P(?=\d|T)(?:\d+Y)?(?:\d+M)?(?:\d+W)?(?:\d+D)?(?:T(?:\d+H)?(?:\d+M)?(?:\d+(?:\.\d+)?S)?)?$/', $val)) {
			$errors[] = sprintf('Property "%s" must be a valid ISO 8601 duration (e.g. PT1H30M).', $propName);

			return null;
		}

		return $val;
	}

	/** @param list<string> $errors */
	private function validateCurrency(string $propName, string $val, array &$errors): ?string
	{
		$upper = strtoupper($val);
		if (1 !== preg_match('/^[A-Z]{3}$/', $upper)) {
			$errors[] = sprintf('Property "%s" must be a 3-letter ISO 4217 currency code (e.g. USD).', $propName);

			return null;
		}

		return $upper;
	}

	/** @param list<string> $errors */
	private function validateCountry(string $propName, string $val, array &$errors): ?string
	{
		$upper = strtoupper($val);
		if (1 !== preg_match('/^[A-Z]{2}$/', $upper)) {
			$errors[] = sprintf('Property "%s" must be a 2-letter ISO 3166-1 alpha-2 country code (e.g. US).', $propName);

			return null;
		}

		return $upper;
	}

	/** @param list<string> $errors */
	private function validateLanguage(string $propName, string $val, array &$errors): ?string
	{
		if (1 !== preg_match('/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/', $val)) {
			$errors[] = sprintf('Property "%s" must be a valid BCP 47 language tag (e.g. en-US).', $propName);

			return null;
		}

		return $val;
	}

	/**
	 * @param list<string> $ranges
	 * @param list<string> $errors
	 */
	private function validateUrl(string $propName, string $val, array $ranges, array &$errors): ?string
	{
		if (UriHelper::isSafeInternalPath($val)) {
			return $val;
		}
		if (null !== UriHelper::parseAbsoluteAuthorityUrl($val, ['http', 'https'], allowCredentials: false, maxLength: 2048)) {
			return $val;
		}
		if (in_array('Text', $ranges, true)) {
			return $val;
		}
		$errors[] = sprintf('Property "%s" must be a valid http(s) URL or root-relative path.', $propName);

		return null;
	}

	/**
	 * @param list<string> $ranges
	 * @param list<string> $errors
	 */
	private function validateEnumerationOrText(string $propName, string $val, array $ranges, array &$errors): ?string
	{
		foreach ($ranges as $range) {
			$members = $this->vocabulary->getEnumerationValues($range);
			if ([] !== $members) {
				$short = str_starts_with($val, 'https://schema.org/') ? substr($val, 19) : $val;
				if (in_array($short, $members, true)) {
					return 'https://schema.org/'.$short;
				}
				if (!in_array('Text', $ranges, true)) {
					$errors[] = sprintf('Property "%s" must be a valid %s value.', $propName, $range);

					return null;
				}
			}
		}

		return $val;
	}
}
