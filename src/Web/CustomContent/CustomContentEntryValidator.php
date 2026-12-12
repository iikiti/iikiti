<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\CustomContent;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Url\UriHelper;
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
		private ?Connection $connection = null,
		private ?DatabaseTableNameResolver $tableNames = null,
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
			if (1 !== preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name)) {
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

			$localized = (bool) ($field['localized'] ?? false);
			$searchable = (bool) ($field['searchable'] ?? false);
			$sortable = (bool) ($field['sortable'] ?? false);
			if (($searchable || $sortable) && !$localized) {
				throw new \InvalidArgumentException(sprintf('Field "%s" cannot be searchable or sortable when localized is false.', $name));
			}

			$deprecated = (bool) ($field['deprecated'] ?? false);
			$deprecatedInVersion = null;
			$deprecatedAt = null;
			if ($deprecated) {
				if (is_numeric($field['deprecatedInVersion'] ?? null)) {
					$parsedVersion = (int) $field['deprecatedInVersion'];
					if ($parsedVersion > 0) {
						$deprecatedInVersion = $parsedVersion;
					}
				}
				if (is_string($field['deprecatedAt'] ?? null) && '' !== trim($field['deprecatedAt'])) {
					try {
						$dt = new \DateTimeImmutable(trim($field['deprecatedAt']));
						$deprecatedAt = $dt->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
					} catch (\Throwable) {
						// Ignore malformed timestamps; drop enforcement fails closed when gracePeriodDays > 0.
					}
				}
			}
			$required = $deprecated ? false : (bool) ($field['required'] ?? false);

			$normalized[] = [
				'name' => $name,
				'label' => trim((string) ($field['label'] ?? ucfirst($name))),
				'type' => $type,
				'required' => $required,
				'localized' => $localized,
				'searchable' => $searchable,
				'filterable' => (bool) ($field['filterable'] ?? false),
				'sortable' => $sortable,
				'options' => is_array($field['options'] ?? null) ? array_values($field['options']) : [],
				'pattern' => $pattern,
				'min' => is_numeric($field['min'] ?? null) ? (float) $field['min'] : null,
				'max' => is_numeric($field['max'] ?? null) ? (float) $field['max'] : null,
				'deprecated' => $deprecated,
				'deprecatedInVersion' => $deprecatedInVersion,
				'deprecatedAt' => $deprecatedAt,
			];
		}

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $values
	 *
	 * @return array<string, mixed>
	 */
	public function validateAndSanitizeEntryValues(ContentTypeDefinition $definition, array $values, ?int $siteId = null): array
	{
		$encoded = json_encode($values, JSON_THROW_ON_ERROR);
		if (strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
			throw new \InvalidArgumentException('Entry payload exceeds 512 KiB limit.');
		}

		$clean = [];
		foreach ($definition->getFieldSchema() as $field) {
			if ((bool) ($field['deprecated'] ?? false)) {
				continue;
			}
			$name = (string) ($field['name'] ?? '');
			$type = (string) ($field['type'] ?? 'text');
			$required = (bool) ($field['required'] ?? false);
			$hasKey = array_key_exists($name, $values);
			$val = $values[$name] ?? null;

			if ($required && (null === $val || '' === $val || [] === $val)) {
				throw new \InvalidArgumentException(sprintf('Field "%s" is required.', $name));
			}
			if (null === $val || (!$required && '' === $val && in_array($type, ['number', 'email', 'url', 'date', 'datetime', 'select'], true))) {
				if ($hasKey) {
					$clean[$name] = null;
				}
				continue;
			}

			$clean[$name] = $this->coerceAndValidateField($field, $type, $val, $required, $siteId);
		}

		return $clean;
	}

	/**
	 * Validates and coerces a single field value against a normalized field definition.
	 *
	 * @param array<string, mixed> $field
	 */
	public function validateFieldValue(array $field, mixed $value, int $siteId, ?string $defaultLocale = null, bool $skipReferenceDbCheck = false): mixed
	{
		$name = (string) ($field['name'] ?? '');
		$type = (string) ($field['type'] ?? 'text');
		$required = (bool) ($field['required'] ?? false);

		if ($required && (null === $value || '' === $value || [] === $value)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" is required.', $name));
		}
		if (null === $value || (!$required && '' === $value && in_array($type, ['number', 'email', 'url', 'date', 'datetime', 'select'], true))) {
			return null;
		}

		if ((bool) ($field['localized'] ?? false) && !is_array($value) && null !== $defaultLocale && '' !== $defaultLocale) {
			$value = [$defaultLocale => $value];
		}

		return $this->coerceAndValidateField($field, $type, $value, $required, $skipReferenceDbCheck ? null : $siteId);
	}

	/**
	 * Batch-validates reference IDs (media, relation, taxonomy) grouped by siteId
	 * in one SQL query per (siteId, type).
	 *
	 * @param array<int, list<int>> $idsBySite
	 *
	 * @return array<int, list<int>> Invalid/missing IDs keyed by siteId
	 */
	public function assertReferenceIdsInSites(string $type, array $idsBySite): array
	{
		if (null === $this->connection || null === $this->tableNames || !in_array($type, ['media', 'relation', 'taxonomy'], true)) {
			return [];
		}

		$table = $this->tableNames->resolve('object_lookup');
		$typeClause = match ($type) {
			'taxonomy' => " AND LOWER(type) = 'taxonomyterm'",
			'media' => " AND LOWER(type) IN ('uploadeddigitalasset', 'externaldigitalasset')",
			default => '',
		};

		$failures = [];
		foreach ($idsBySite as $siteId => $ids) {
			$unique = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
			if ([] === $unique) {
				continue;
			}
			$placeholders = implode(',', array_fill(0, count($unique), '?'));
			$params = $unique;
			$params[] = $siteId;
			$foundRaw = $this->connection->fetchFirstColumn(
				sprintf('SELECT DISTINCT id FROM %s WHERE id IN (%s) AND (site_id = ? OR site_id = 0)%s', $table, $placeholders, $typeClause),
				$params,
			);
			$found = array_map(static fn (mixed $v): int => (int) $v, $foundRaw);
			$missing = array_values(array_diff($unique, $found));
			if ([] !== $missing) {
				$failures[$siteId] = $missing;
			}
		}

		return $failures;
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
	private function coerceAndValidateField(array $field, string $type, mixed $val, bool $required = false, ?int $siteId = null): mixed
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
				$localizedOut[$tag->getTag()] = $this->coerceScalarField($field, $type, $localeVal, $siteId);
			}
			if ($required && [] === $localizedOut) {
				throw new \InvalidArgumentException(sprintf('Field "%s" is required.', $name));
			}

			return $localizedOut;
		}

		return $this->coerceScalarField($field, $type, $val, $siteId);
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private function coerceScalarField(array $field, string $type, mixed $val, ?int $siteId = null): mixed
	{
		$name = (string) ($field['name'] ?? '');
		if (in_array($type, ['text', 'textarea', 'richtext', 'email', 'url', 'date', 'datetime', 'select'], true) && !is_string($val)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a string.', $name));
		}
		if ('richtext' === $type) {
			return $this->richTextSanitizer->sanitize($val);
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
			$rawUrl = $val;
			if (null === UriHelper::parseAbsoluteAuthorityUrl($rawUrl, ['http', 'https'])) {
				throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid http/https URL.', $name));
			}
		}
		if ('date' === $type && '' !== $val) {
			$dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $val);
			if (false === $dt || $dt->format('Y-m-d') !== $val) {
				throw new \InvalidArgumentException(sprintf('Field "%s" must be a YYYY-MM-DD date.', $name));
			}
		}
		if ('datetime' === $type && '' !== $val) {
			try {
				new \DateTimeImmutable($val);
			} catch (\Throwable) {
				throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid ISO-8601 datetime.', $name));
			}
		}
		if ('select' === $type && '' !== $val) {
			$options = is_array($field['options'] ?? null) ? array_map('strval', $field['options']) : [];
			if ([] !== $options && !in_array($val, $options, true)) {
				throw new \InvalidArgumentException(sprintf('Field "%s" contains an invalid option.', $name));
			}
		}
		if ('multiselect' === $type) {
			if (!is_array($val) || !array_is_list($val)) {
				throw new \InvalidArgumentException(sprintf('Field "%s" must be a list.', $name));
			}
			$options = is_array($field['options'] ?? null) ? array_map('strval', $field['options']) : [];
			$out = [];
			foreach ($val as $item) {
				if (!is_string($item)) {
					throw new \InvalidArgumentException(sprintf('Field "%s" must contain string options.', $name));
				}
				if ([] !== $options && !in_array($item, $options, true)) {
					throw new \InvalidArgumentException(sprintf('Field "%s" contains an invalid option.', $name));
				}
				$out[] = $item;
			}

			return $out;
		}
		if (in_array($type, ['media', 'relation', 'taxonomy'], true)) {
			$ids = is_array($val) ? $val : [$val];
			$cleanIds = [];
			foreach ($ids as $idItem) {
				if (is_int($idItem) || (is_string($idItem) && 1 === preg_match('/^\d+$/', $idItem))) {
					$intId = (int) $idItem;
					if ($intId > 0) {
						$cleanIds[] = $intId;
						continue;
					}
				}
				throw new \InvalidArgumentException(sprintf('Field "%s" must contain positive integer ID(s).', $name));
			}
			if (null !== $siteId && null !== $this->connection && null !== $this->tableNames && [] !== $cleanIds) {
				$this->assertIdsInSite($name, $type, $cleanIds, $siteId);
			}

			return is_array($val) ? $cleanIds : ($cleanIds[0] ?? null);
		}
		if ('json' === $type && !is_array($val)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a JSON object or array.', $name));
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

	/** @param list<int> $ids */
	private function assertIdsInSite(string $fieldName, string $type, array $ids, int $siteId): void
	{
		if (null === $this->connection || null === $this->tableNames) {
			return;
		}
		$unique = array_values(array_unique($ids));
		$placeholders = implode(',', array_fill(0, count($unique), '?'));
		$table = $this->tableNames->resolve('object_lookup');
		$typeClause = match ($type) {
			'taxonomy' => " AND LOWER(type) = 'taxonomyterm'",
			'media' => " AND LOWER(type) IN ('uploadeddigitalasset', 'externaldigitalasset')",
			default => '',
		};
		$params = $unique;
		$params[] = $siteId;
		$found = (int) $this->connection->fetchOne(
			sprintf('SELECT COUNT(DISTINCT id) FROM %s WHERE id IN (%s) AND (site_id = ? OR site_id = 0)%s', $table, $placeholders, $typeClause),
			$params,
		);
		if ($found !== count($unique)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" references an unknown or cross-site %s ID.', $fieldName, $type));
		}
	}
}
