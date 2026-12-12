<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;

/**
 * Minimal allow-list coercion matrix for safe field-type migrations.
 */
final readonly class FieldValueCoercer
{
	/**
	 * Supported type-to-type coercions: fromType => list<toType>.
	 *
	 * @var array<string, list<string>>
	 */
	private const ALLOWED_TYPE_PAIRS = [
		'text' => ['textarea', 'richtext', 'number'],
		'textarea' => ['text', 'richtext'],
		'number' => ['text'],
		'select' => ['multiselect'],
		'multiselect' => ['select'],
		'date' => ['datetime'],
		'datetime' => ['date'],
		'relation' => ['relation'],
	];

	public function __construct(
		private RichTextSanitizer $richTextSanitizer,
	) {
	}

	public function isSupported(string $fromType, string $toType, bool $fromLocalized = false, bool $toLocalized = false): bool
	{
		if ($fromType === $toType) {
			return $fromLocalized !== $toLocalized || 'relation' === $fromType;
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
		if ($fromLocalized && !$toLocalized) {
			return true;
		}

		return false;
	}

	/**
	 * Coerces a stored value from the source field definition to the target field definition.
	 *
	 * @param array<string, mixed> $fromField
	 * @param array<string, mixed> $toField
	 *
	 * @return array{ok: bool, value: mixed, reason: ?string}
	 */
	public function coerce(array $fromField, array $toField, mixed $value, string $defaultLocale = 'en'): array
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

		// Handle scalar <-> localized transitions first.
		if (!$fromLocalized && $toLocalized) {
			$coerced = $fromType === $toType ?
				['ok' => true, 'value' => $value, 'reason' => null] :
				$this->coerceScalar($fromType, $toType, $value);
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

			return $fromType === $toType ?
				['ok' => true, 'value' => $picked, 'reason' => null] :
				$this->coerceScalar($fromType, $toType, $picked);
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
				$coerced = $this->coerceScalar($fromType, $toType, $localeVal);
				if (!$coerced['ok']) {
					return $coerced;
				}
				$out[$locale] = $coerced['value'];
			}

			return ['ok' => true, 'value' => $out, 'reason' => null];
		}

		return $this->coerceScalar($fromType, $toType, $value);
	}

	/**
	 * @return array{ok: bool, value: mixed, reason: ?string}
	 */
	private function coerceScalar(string $fromType, string $toType, mixed $value): array
	{
		if ($fromType === $toType) {
			if ('relation' === $fromType) {
				if (is_array($value)) {
					if (1 === count($value) && is_numeric($value[0] ?? null)) {
						return ['ok' => true, 'value' => (int) $value[0], 'reason' => null];
					}
					if ([] === $value) {
						return ['ok' => true, 'value' => null, 'reason' => null];
					}

					return ['ok' => false, 'value' => null, 'reason' => 'Relation list has multiple values and cannot be coerced to a single ID.'];
				}
				if (is_int($value) || (is_string($value) && 1 === preg_match('/^\d+$/', $value))) {
					return ['ok' => true, 'value' => [(int) $value], 'reason' => null];
				}

				return ['ok' => false, 'value' => null, 'reason' => 'Invalid relation ID value.'];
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

		return ['ok' => false, 'value' => null, 'reason' => sprintf('Unsupported coercion from "%s" to "%s".', $fromType, $toType)];
	}
}
