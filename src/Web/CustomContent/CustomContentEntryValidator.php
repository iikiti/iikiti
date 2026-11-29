<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\CustomContent;

use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;

/**
 * Validates {@see ContentTypeDefinition} field schemas (with ReDoS pattern
 * protection) and validates/sanitizes {@see CustomContentEntry} payloads
 * (with a 512 KiB payload size cap).
 */
final readonly class CustomContentEntryValidator
{
	public const MAX_PAYLOAD_BYTES = 524_288;
	public const MAX_REGEX_LENGTH = 256;

	/** @var list<string> */
	public const FIELD_TYPES = [
		'text',
		'textarea',
		'richtext',
		'number',
		'boolean',
		'date',
		'datetime',
		'email',
		'url',
		'select',
		'multiselect',
		'media',
		'relation',
		'taxonomy',
		'json',
	];

	/** @var list<string> */
	public const RESERVED_FIELD_NAMES = [
		'title', 'slug', 'blocks', 'blocks_draft', 'dynamic_blocks', 'dynamic_blocks_draft',
		'dynamic_blocks_locales', 'dynamic_blocks_draft_locales', 'settings', 'settings_draft',
		'template_id', 'content_epoch', 'draft_version', 'dynamic_version', 'settings_version',
	];

	public function __construct(
		private RichTextSanitizer $richTextSanitizer,
	) {
	}

	/**
	 * @param array<int|string, mixed> $fields
	 *
	 * @return list<array<string, mixed>>
	 */
	public function validateAndNormalizeSchema(array $fields): array
	{
		$normalized = [];
		$seen = [];
		foreach ($fields as $idx => $field) {
			if (!is_array($field)) {
				throw new \InvalidArgumentException(sprintf('Field #%d must be an object.', (int) $idx));
			}
			$name = strtolower(trim((string) ($field['name'] ?? '')));
			if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name)) {
				throw new \InvalidArgumentException(sprintf('Field name "%s" must match /^[a-z][a-z0-9_]{0,63}$/.', $name));
			}
			if (in_array($name, self::RESERVED_FIELD_NAMES, true)) {
				throw new \InvalidArgumentException(sprintf('Field name "%s" is reserved.', $name));
			}
			if (isset($seen[$name])) {
				throw new \InvalidArgumentException(sprintf('Duplicate field name "%s".', $name));
			}
			$seen[$name] = true;

			$type = strtolower(trim((string) ($field['type'] ?? 'text')));
			if (!in_array($type, self::FIELD_TYPES, true)) {
				throw new \InvalidArgumentException(sprintf('Unsupported field type "%s".', $type));
			}

			$pattern = is_string($field['pattern'] ?? null) ? $field['pattern'] : null;
			if (null !== $pattern && '' !== $pattern) {
				$this->assertSafeRegex($pattern);
			}

			$normalized[] = [
				'name' => $name,
				'label' => trim((string) ($field['label'] ?? ucfirst($name))),
				'type' => $type,
				'required' => (bool) ($field['required'] ?? false),
				'localized' => (bool) ($field['localized'] ?? false),
				'searchable' => (bool) ($field['searchable'] ?? false),
				'filterable' => (bool) ($field['filterable'] ?? false),
				'sortable' => (bool) ($field['sortable'] ?? false),
				'options' => is_array($field['options'] ?? null) ? array_values($field['options']) : [],
				'pattern' => $pattern,
				'min' => is_numeric($field['min'] ?? null) ? (float) $field['min'] : null,
				'max' => is_numeric($field['max'] ?? null) ? (float) $field['max'] : null,
			];
		}

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $values
	 *
	 * @return array<string, mixed>
	 */
	public function validateAndSanitizeEntryValues(ContentTypeDefinition $definition, array $values): array
	{
		$encoded = json_encode($values, JSON_THROW_ON_ERROR);
		if (strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
			throw new \InvalidArgumentException('Entry payload exceeds 512 KiB limit.');
		}

		$clean = [];
		foreach ($definition->getFieldSchema() as $field) {
			$name = (string) ($field['name'] ?? '');
			$type = (string) ($field['type'] ?? 'text');
			$required = (bool) ($field['required'] ?? false);
			$val = $values[$name] ?? null;

			if ($required && (null === $val || '' === $val || [] === $val)) {
				throw new \InvalidArgumentException(sprintf('Field "%s" is required.', $name));
			}
			if (null === $val || (!$required && '' === $val && in_array($type, ['number', 'email', 'url', 'date', 'datetime'], true))) {
				continue;
			}

			$clean[$name] = $this->coerceAndValidateField($field, $type, $val);
		}

		return $clean;
	}

	private function assertSafeRegex(string $pattern): void
	{
		if (strlen($pattern) > self::MAX_REGEX_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Regex pattern exceeds %d characters.', self::MAX_REGEX_LENGTH));
		}
		// Reject nested groups, quantifiers on groups containing quantifiers/alternations, and backreferences.
		if (1 === preg_match('/\((?:[^()]*[+*?{][^()]*|[^()]*\|[^()]*|[^()]*\([^()]*)\)[+*?{]|\\[1-9]/', $pattern)) {
			throw new \InvalidArgumentException('Regex pattern contains unsafe nested quantifiers or backreferences.');
		}
		$escapedPattern = preg_replace('/(?<!\\\\)(?:\\\\\\\\)*\K~/', '\\~', $pattern) ?? $pattern;
		$delimited = '~'.$escapedPattern.'~u';
		if (false === @preg_match($delimited, '')) {
			throw new \InvalidArgumentException('Invalid regular expression pattern.');
		}
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function coerceAndValidateField(array $field, string $type, mixed $val): mixed
	{
		$name = (string) ($field['name'] ?? '');
		if ((bool) ($field['localized'] ?? false) && is_array($val)) {
			$localizedOut = [];
			foreach ($val as $localeKey => $localeVal) {
				$tag = is_string($localeKey) ? LocaleTag::tryFromString($localeKey) : null;
				if (null === $tag) {
					throw new \InvalidArgumentException(sprintf('Field "%s" contains invalid locale key.', $name));
				}
				if (null === $localeVal || '' === $localeVal) {
					continue;
				}
				$localizedOut[$tag->getTag()] = $this->coerceScalarField($field, $type, $localeVal);
			}

			return $localizedOut;
		}

		return $this->coerceScalarField($field, $type, $val);
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function coerceScalarField(array $field, string $type, mixed $val): mixed
	{
		$name = (string) ($field['name'] ?? '');
		if (in_array($type, ['text', 'textarea', 'richtext', 'email', 'url', 'date', 'datetime', 'select'], true) && !is_string($val)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a string.', $name));
		}
		if ('richtext' === $type) {
			return $this->richTextSanitizer->sanitize((string) $val);
		}
		if ('boolean' === $type) {
			return (bool) $val;
		}
		if ('number' === $type) {
			if (!is_numeric($val)) {
				throw new \InvalidArgumentException(sprintf('Field "%s" must be numeric.', $name));
			}
			$num = (float) $val;
			if (isset($field['min']) && is_numeric($field['min']) && $num < (float) $field['min']) {
				throw new \InvalidArgumentException(sprintf('Field "%s" must be >= %s.', $name, $field['min']));
			}
			if (isset($field['max']) && is_numeric($field['max']) && $num > (float) $field['max']) {
				throw new \InvalidArgumentException(sprintf('Field "%s" must be <= %s.', $name, $field['max']));
			}

			return $num;
		}
		if ('email' === $type && '' !== $val && false === filter_var($val, FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid email.', $name));
		}
		if ('url' === $type && '' !== $val) {
			$scheme = strtolower((string) parse_url((string) $val, PHP_URL_SCHEME));
			if (!in_array($scheme, ['http', 'https'], true)) {
				throw new \InvalidArgumentException(sprintf('Field "%s" must be an http/https URL.', $name));
			}
		}
		if (is_string($val) && is_string($field['pattern'] ?? null) && '' !== $field['pattern']) {
			$escapedPattern = preg_replace('/(?<!\\\\)(?:\\\\\\\\)*\K~/', '\\~', $field['pattern']) ?? $field['pattern'];
			$delimited = '~'.$escapedPattern.'~u';
			$prevLimit = ini_get('pcre.backtrack_limit');
			ini_set('pcre.backtrack_limit', '10000');
			try {
				$matched = @preg_match($delimited, $val);
				$lastErr = preg_last_error();
			} finally {
				if (false !== $prevLimit) {
					ini_set('pcre.backtrack_limit', $prevLimit);
				}
			}
			if (PREG_BACKTRACK_LIMIT_ERROR === $lastErr || 1 !== $matched) {
				throw new \InvalidArgumentException(sprintf('Field "%s" does not match the required pattern.', $name));
			}
		}

		return $val;
	}
}
