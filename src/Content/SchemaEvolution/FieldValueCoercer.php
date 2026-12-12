<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;

/**
 * Allow-list coercion matrix (with optional valueMap remapping) for safe
 * field-type migrations.
 */
final readonly class FieldValueCoercer
{
	/**
	 * Supported type-to-type coercions: fromType => list<toType>.
	 *
	 * @var array<string, list<string>>
	 */
	private const ALLOWED_TYPE_PAIRS = [
		'text' => ['textarea', 'richtext', 'number', 'email', 'url', 'boolean', 'select', 'date', 'datetime', 'json'],
		'textarea' => ['text', 'richtext', 'json'],
		'number' => ['text', 'boolean'],
		'boolean' => ['text', 'number'],
		'email' => ['text'],
		'url' => ['text'],
		'select' => ['multiselect', 'text'],
		'multiselect' => ['select'],
		'date' => ['datetime', 'text'],
		'datetime' => ['date', 'text'],
		'json' => ['text', 'textarea'],
		'relation' => ['relation'],
		'media' => ['media'],
		'taxonomy' => ['taxonomy'],
	];

	public function __construct(
		private RichTextSanitizer $richTextSanitizer,
	) {
	}

	public function isSupported(string $fromType, string $toType, bool $fromLocalized = false, bool $toLocalized = false): bool
	{
		if ($fromType === $toType) {
			return $fromLocalized !== $toLocalized || in_array($fromType, ['relation', 'media', 'taxonomy', 'select', 'multiselect', 'text'], true);
		}

		return in_array($toType, self::ALLOWED_TYPE_PAIRS[$fromType] ?? [], true);
	}

	public function isLossy(string $fromType, string $toType, bool $fromLocalized = false, bool $toLocalized = false): bool
	{
		if ('datetime' === $fromType && 'date' === $toType) {
			return true;
		}
		if ('multiselect' === $fromType && 'select' === $toType) {
			return true;
		}
		if ('json' === $fromType && in_array($toType, ['text', 'textarea'], true)) {
			return true;
		}
		if ($fromLocalized && !$toLocalized) {
			return true;
		}

		return false;
	}

	/**
	 * Coerces a stored value from the source field definition to the target field definition.
	 *
	 * @param array<string, mixed>      $fromField
	 * @param array<string, mixed>      $toField
	 * @param array<string, mixed>|null $valueMap
	 *
	 * @return array{ok: bool, value: mixed, reason: ?string}
	 */
	public function coerce(array $fromField, array $toField, mixed $value, string $defaultLocale = 'en', ?array $valueMap = null): array
	{
		if (null === $value) {
			return ['ok' => true, 'value' => null, 'reason' => null];
		}

		$fromType = (string) ($fromField['type'] ?? 'text');
		$toType = (string) ($toField['type'] ?? 'text');
		$fromLocalized = (bool) ($fromField['localized'] ?? false);
		$toLocalized = (bool) ($toField['localized'] ?? false);

		if (!$this->isSupported($fromType, $toType, $fromLocalized, $toLocalized)) {
			return ['ok' => false, 'value' => null, 'reason' => sprintf('Unsupported coercion from "%s" to "%s".', $fromType, $toType)];
		}

		if (!$fromLocalized && $toLocalized) {
			$mapped = $this->applyValueMap($value, $valueMap);
			$coerced = $fromType === $toType && null === $valueMap ?
				['ok' => true, 'value' => $mapped, 'reason' => null] :
				$this->coerceScalar($fromType, $toType, $mapped);
			if (!$coerced['ok']) {
				return $coerced;
			}
			$locale = '' !== trim($defaultLocale) ? trim($defaultLocale) : 'en';

			return ['ok' => true, 'value' => [$locale => $coerced['value']], 'reason' => null];
		}

		if ($fromLocalized && !$toLocalized) {
			if (!is_array($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected localized map.'];
			}
			$picked = $value[$defaultLocale] ?? null;
			if (null === $picked) {
				foreach ($value as $candidate) {
					if (null !== $candidate && '' !== $candidate) {
						$picked = $candidate;
						break;
					}
				}
			}
			if (null === $picked) {
				return ['ok' => true, 'value' => null, 'reason' => null];
			}
			$mapped = $this->applyValueMap($picked, $valueMap);

			return $fromType === $toType && null === $valueMap ?
				['ok' => true, 'value' => $mapped, 'reason' => null] :
				$this->coerceScalar($fromType, $toType, $mapped);
		}

		if ($fromLocalized) {
			if (!is_array($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected localized map.'];
			}
			$out = [];
			foreach ($value as $locale => $localeVal) {
				if (null === $localeVal || '' === $localeVal) {
					continue;
				}
				$mapped = $this->applyValueMap($localeVal, $valueMap);
				$coerced = $this->coerceScalar($fromType, $toType, $mapped);
				if (!$coerced['ok']) {
					return $coerced;
				}
				$out[$locale] = $coerced['value'];
			}

			return ['ok' => true, 'value' => $out, 'reason' => null];
		}

		return $this->coerceScalar($fromType, $toType, $this->applyValueMap($value, $valueMap));
	}

	/**
	 * @param array<string, mixed>|null $valueMap
	 */
	private function applyValueMap(mixed $value, ?array $valueMap): mixed
	{
		if (null === $valueMap || [] === $valueMap) {
			return $value;
		}
		$keyFor = static fn (mixed $v): string => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
		if (is_array($value) && array_is_list($value)) {
			return array_map(
				static fn (mixed $item): mixed => is_scalar($item) && array_key_exists($keyFor($item), $valueMap) ? $valueMap[$keyFor($item)] : $item,
				$value,
			);
		}
		if (is_scalar($value) && array_key_exists($keyFor($value), $valueMap)) {
			return $valueMap[$keyFor($value)];
		}

		return $value;
	}

	/**
	 * @return array{ok: bool, value: mixed, reason: ?string}
	 */
	private function coerceScalar(string $fromType, string $toType, mixed $value): array
	{
		if ($fromType === $toType) {
			if (in_array($fromType, ['relation', 'media', 'taxonomy'], true)) {
				if (is_array($value)) {
					if ([] === $value) {
						return ['ok' => true, 'value' => null, 'reason' => null];
					}
					if (array_is_list($value) && 1 === count($value) && is_numeric($value[0])) {
						return ['ok' => true, 'value' => (int) $value[0], 'reason' => null];
					}

					return ['ok' => false, 'value' => null, 'reason' => sprintf('%s list has multiple or invalid values and cannot be coerced to a single ID.', ucfirst($fromType))];
				}
				if (is_int($value) || (is_string($value) && 1 === preg_match('/^\d+$/', $value))) {
					return ['ok' => true, 'value' => [(int) $value], 'reason' => null];
				}

				return ['ok' => false, 'value' => null, 'reason' => sprintf('Invalid %s ID value.', $fromType)];
			}

			return ['ok' => true, 'value' => $value, 'reason' => null];
		}

		if (('text' === $fromType && 'textarea' === $toType) || ('textarea' === $fromType && 'text' === $toType)) {
			if (!is_string($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected string value.'];
			}

			return ['ok' => true, 'value' => $value, 'reason' => null];
		}

		if (in_array($fromType, ['text', 'textarea'], true) && 'richtext' === $toType) {
			if (!is_string($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected string value.'];
			}
			$escaped = '<p>'.nl2br(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')).'</p>';

			return ['ok' => true, 'value' => $this->richTextSanitizer->sanitize($escaped), 'reason' => null];
		}

		if ('text' === $fromType && 'number' === $toType) {
			if (!is_string($value) || !is_numeric(trim($value))) {
				return ['ok' => false, 'value' => null, 'reason' => 'Value is not numeric.'];
			}

			return ['ok' => true, 'value' => (float) trim($value), 'reason' => null];
		}

		if ('number' === $fromType && 'text' === $toType) {
			if (!is_numeric($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected numeric value.'];
			}

			return ['ok' => true, 'value' => (string) $value, 'reason' => null];
		}

		if ('select' === $fromType && 'multiselect' === $toType) {
			if (!is_string($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected string option.'];
			}

			return ['ok' => true, 'value' => '' === $value ? [] : [$value], 'reason' => null];
		}

		if ('multiselect' === $fromType && 'select' === $toType) {
			if (!is_array($value) || !array_is_list($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected list of options.'];
			}
			if ([] === $value) {
				return ['ok' => true, 'value' => null, 'reason' => null];
			}
			if (count($value) > 1) {
				return ['ok' => false, 'value' => null, 'reason' => 'Multiselect contains multiple values and cannot be coerced to select.'];
			}
			if (!is_string($value[0])) {
				return ['ok' => false, 'value' => null, 'reason' => 'Multiselect element must be a string.'];
			}

			return ['ok' => true, 'value' => $value[0], 'reason' => null];
		}

		if ('date' === $fromType && 'datetime' === $toType) {
			if (!is_string($value) || '' === $value) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected YYYY-MM-DD date string.'];
			}
			$dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
			if (false === $dt || $dt->format('Y-m-d') !== $value) {
				return ['ok' => false, 'value' => null, 'reason' => 'Invalid YYYY-MM-DD date value.'];
			}

			return ['ok' => true, 'value' => $dt->format('Y-m-d\T00:00:00\Z'), 'reason' => null];
		}

		if ('datetime' === $fromType && 'date' === $toType) {
			if (!is_string($value) || '' === $value) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected ISO-8601 datetime string.'];
			}
			try {
				$dt = new \DateTimeImmutable($value);
			} catch (\Throwable) {
				return ['ok' => false, 'value' => null, 'reason' => 'Invalid ISO-8601 datetime value.'];
			}

			return ['ok' => true, 'value' => $dt->format('Y-m-d'), 'reason' => null];
		}

		if ('text' === $fromType && 'email' === $toType) {
			if (!is_string($value) || '' === trim($value) || false === filter_var(trim($value), FILTER_VALIDATE_EMAIL)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Value is not a valid email address.'];
			}

			return ['ok' => true, 'value' => trim($value), 'reason' => null];
		}

		if ('text' === $fromType && 'url' === $toType) {
			if (!is_string($value) || null === UriHelper::parseAbsoluteAuthorityUrl(trim($value), ['http', 'https'])) {
				return ['ok' => false, 'value' => null, 'reason' => 'Value is not a valid http/https URL.'];
			}

			return ['ok' => true, 'value' => trim($value), 'reason' => null];
		}

		if (in_array($fromType, ['email', 'url', 'select', 'date', 'datetime'], true) && 'text' === $toType) {
			if (!is_string($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected string value.'];
			}

			return ['ok' => true, 'value' => $value, 'reason' => null];
		}

		if ('text' === $fromType && 'select' === $toType) {
			if (!is_string($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected string value.'];
			}

			return ['ok' => true, 'value' => $value, 'reason' => null];
		}

		if ('text' === $fromType && 'boolean' === $toType) {
			if (!is_string($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected string boolean.'];
			}
			$lower = strtolower(trim($value));
			if (in_array($lower, ['true', '1', 'yes', 'on'], true)) {
				return ['ok' => true, 'value' => true, 'reason' => null];
			}
			if (in_array($lower, ['false', '0', 'no', 'off'], true)) {
				return ['ok' => true, 'value' => false, 'reason' => null];
			}

			return ['ok' => false, 'value' => null, 'reason' => 'String cannot be coerced to boolean.'];
		}

		if ('boolean' === $fromType && 'text' === $toType) {
			return ['ok' => true, 'value' => is_string($value) ? $value : ((bool) $value ? 'true' : 'false'), 'reason' => null];
		}

		if ('boolean' === $fromType && 'number' === $toType) {
			return ['ok' => true, 'value' => (bool) $value ? 1.0 : 0.0, 'reason' => null];
		}

		if ('number' === $fromType && 'boolean' === $toType) {
			if (!is_numeric($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected numeric 0 or 1.'];
			}
			$f = (float) $value;
			if (0.0 === $f) {
				return ['ok' => true, 'value' => false, 'reason' => null];
			}
			if (1.0 === $f) {
				return ['ok' => true, 'value' => true, 'reason' => null];
			}

			return ['ok' => false, 'value' => null, 'reason' => 'Only numeric 0 or 1 can be coerced to boolean.'];
		}

		if ('text' === $fromType && 'date' === $toType) {
			if (!is_string($value) || '' === trim($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected YYYY-MM-DD date string.'];
			}
			$trimmed = trim($value);
			$dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, new \DateTimeZone('UTC'));
			if (false === $dt || $dt->format('Y-m-d') !== $trimmed) {
				return ['ok' => false, 'value' => null, 'reason' => 'Invalid YYYY-MM-DD date value.'];
			}

			return ['ok' => true, 'value' => $trimmed, 'reason' => null];
		}

		if ('text' === $fromType && 'datetime' === $toType) {
			if (!is_string($value) || '' === trim($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected ISO-8601 datetime string.'];
			}
			try {
				$dt = new \DateTimeImmutable(trim($value));
			} catch (\Throwable) {
				return ['ok' => false, 'value' => null, 'reason' => 'Invalid ISO-8601 datetime value.'];
			}

			return ['ok' => true, 'value' => $dt->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM), 'reason' => null];
		}

		if (in_array($fromType, ['text', 'textarea'], true) && 'json' === $toType) {
			if (!is_string($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected JSON string.'];
			}
			try {
				$decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				return ['ok' => false, 'value' => null, 'reason' => 'Invalid JSON string.'];
			}
			if (!is_array($decoded)) {
				return ['ok' => false, 'value' => null, 'reason' => 'JSON value must decode to an object or array.'];
			}

			return ['ok' => true, 'value' => $decoded, 'reason' => null];
		}

		if ('json' === $fromType && in_array($toType, ['text', 'textarea'], true)) {
			if (!is_array($value)) {
				return ['ok' => false, 'value' => null, 'reason' => 'Expected JSON array/object.'];
			}

			return ['ok' => true, 'value' => json_encode($value, JSON_THROW_ON_ERROR), 'reason' => null];
		}

		return ['ok' => false, 'value' => null, 'reason' => sprintf('Unsupported coercion from "%s" to "%s".', $fromType, $toType)];
	}
}
