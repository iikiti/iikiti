<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;

final readonly class FieldMigrationOperation
{
	public const TYPE_RENAME = 'rename';
	public const TYPE_COERCE = 'coerce';
	public const TYPE_BACKFILL = 'backfill';
	public const TYPE_DEPRECATE = 'deprecate';
	public const TYPE_UNDEPRECATE = 'undeprecate';
	public const TYPE_DROP = 'drop';

	public const ON_FAILURE_ABORT = 'abort';
	public const ON_FAILURE_NULL = 'null';
	public const ON_FAILURE_DEFAULT = 'default';
	public const ON_FAILURE_KEEP = 'keep';

	public const WHEN_EMPTY = 'empty';
	public const WHEN_INVALID = 'invalid';
	public const WHEN_EMPTY_OR_INVALID = 'empty_or_invalid';

	public const MAX_OPERATIONS = 20;
	public const MAX_VALUE_MAP_ENTRIES = 100;

	/** @var list<string> */
	public const TYPES = [
		self::TYPE_RENAME,
		self::TYPE_COERCE,
		self::TYPE_BACKFILL,
		self::TYPE_DEPRECATE,
		self::TYPE_UNDEPRECATE,
		self::TYPE_DROP,
	];

	/** @var list<string> */
	public const ON_FAILURE_MODES = [
		self::ON_FAILURE_ABORT,
		self::ON_FAILURE_NULL,
		self::ON_FAILURE_DEFAULT,
		self::ON_FAILURE_KEEP,
	];

	/** @var list<string> */
	public const WHEN_MODES = [
		self::WHEN_EMPTY,
		self::WHEN_INVALID,
		self::WHEN_EMPTY_OR_INVALID,
	];

	/**
	 * @param array<string, mixed>|null $valueMap
	 */
	public function __construct(
		public string $type,
		public string $field,
		public ?string $to = null,
		public ?string $toType = null,
		public string $onFailure = self::ON_FAILURE_ABORT,
		public mixed $value = null,
		public string $when = self::WHEN_EMPTY,
		public bool $purgeOrphans = false,
		public bool $bypassGracePeriod = false,
		public ?array $valueMap = null,
	) {
	}

	public static function legacyFieldNameFor(string $field): string
	{
		return substr($field, 0, 56).'__legacy';
	}

	/**
	 * @param array<int|string, mixed> $rawOperations
	 *
	 * @return list<self>
	 */
	public static function parseList(array $rawOperations): array
	{
		if (count($rawOperations) > self::MAX_OPERATIONS) {
			throw new \InvalidArgumentException(sprintf('At most %d schema migration operations are allowed per request.', self::MAX_OPERATIONS));
		}

		$ops = [];
		$seenFields = [];
		$renameTargets = [];
		foreach ($rawOperations as $idx => $raw) {
			if (!is_array($raw)) {
				throw new \InvalidArgumentException(sprintf('Operation #%d must be an object.', (int) $idx));
			}
			$op = self::fromArray($raw);
			if (isset($seenFields[$op->field])) {
				throw new \InvalidArgumentException(sprintf('At most one operation per field is allowed ("%s" specified multiple times).', $op->field));
			}
			$seenFields[$op->field] = true;
			if (self::TYPE_RENAME === $op->type && null !== $op->to) {
				$renameTargets[$op->to] = true;
			}
			$ops[] = $op;
		}

		foreach ($ops as $op) {
			if (self::TYPE_RENAME !== $op->type && isset($renameTargets[$op->field])) {
				throw new \InvalidArgumentException(sprintf('Cannot combine rename target "%s" with another operation on "%s" in the same request.', $op->field, $op->field));
			}
		}

		return $ops;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$type = strtolower(trim((string) ($data['type'] ?? '')));
		if (!in_array($type, self::TYPES, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported schema migration operation "%s".', $type));
		}

		if (self::TYPE_RENAME === $type) {
			$from = self::normalizeFieldName((string) ($data['from'] ?? $data['field'] ?? ''), 'from');
			$to = self::normalizeFieldName((string) ($data['to'] ?? ''), 'to');
			if ($from === $to) {
				throw new \InvalidArgumentException(sprintf('Rename operation target "%s" must differ from source.', $to));
			}

			return new self(
				type: $type,
				field: $from,
				to: $to,
				purgeOrphans: (bool) ($data['purgeOrphans'] ?? false),
			);
		}

		$field = self::normalizeFieldName((string) ($data['field'] ?? ''), 'field');

		if (self::TYPE_COERCE === $type) {
			$toType = strtolower(trim((string) ($data['toType'] ?? '')));
			if (!in_array($toType, CustomContentEntryValidator::FIELD_TYPES, true)) {
				throw new \InvalidArgumentException(sprintf('Unsupported coerce target type "%s".', $toType));
			}
			$onFailure = strtolower(trim((string) ($data['onFailure'] ?? self::ON_FAILURE_ABORT)));
			if (!in_array($onFailure, self::ON_FAILURE_MODES, true)) {
				throw new \InvalidArgumentException(sprintf('Unsupported onFailure mode "%s". Allowed: %s.', $onFailure, implode(', ', self::ON_FAILURE_MODES)));
			}

			$valueMap = self::parseValueMap($data['valueMap'] ?? null, $field);

			return new self(
				type: $type,
				field: $field,
				toType: $toType,
				onFailure: $onFailure,
				value: $data['defaultValue'] ?? $data['value'] ?? null,
				valueMap: $valueMap,
			);
		}

		if (self::TYPE_BACKFILL === $type) {
			if (!array_key_exists('value', $data)) {
				throw new \InvalidArgumentException(sprintf('Backfill operation for "%s" requires a "value".', $field));
			}
			$when = strtolower(trim((string) ($data['when'] ?? self::WHEN_EMPTY)));
			if (!in_array($when, self::WHEN_MODES, true)) {
				throw new \InvalidArgumentException(sprintf('Unsupported backfill "when" mode "%s".', $when));
			}

			return new self(
				type: $type,
				field: $field,
				value: $data['value'],
				when: $when,
				purgeOrphans: (bool) ($data['purgeOrphans'] ?? false),
				valueMap: self::parseValueMap($data['valueMap'] ?? null, $field),
			);
		}

		return new self(
			type: $type,
			field: $field,
			purgeOrphans: (bool) ($data['purgeOrphans'] ?? false),
			bypassGracePeriod: self::TYPE_DROP === $type && (bool) ($data['bypassGracePeriod'] ?? false),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return match ($this->type) {
			self::TYPE_RENAME => [
				'type' => $this->type,
				'from' => $this->field,
				'to' => $this->to,
				'purgeOrphans' => $this->purgeOrphans,
			],
			self::TYPE_COERCE => array_filter([
				'type' => $this->type,
				'field' => $this->field,
				'toType' => $this->toType,
				'onFailure' => $this->onFailure,
				'defaultValue' => $this->value,
				'valueMap' => $this->valueMap,
			], static fn (mixed $v, string $k): bool => 'valueMap' !== $k || null !== $v, ARRAY_FILTER_USE_BOTH),
			self::TYPE_BACKFILL => array_filter([
				'type' => $this->type,
				'field' => $this->field,
				'value' => $this->value,
				'when' => $this->when,
				'purgeOrphans' => $this->purgeOrphans,
				'valueMap' => $this->valueMap,
			], static fn (mixed $v, string $k): bool => 'valueMap' !== $k || null !== $v, ARRAY_FILTER_USE_BOTH),
			self::TYPE_DROP => array_filter([
				'type' => $this->type,
				'field' => $this->field,
				'bypassGracePeriod' => $this->bypassGracePeriod ? true : null,
			], static fn (mixed $v): bool => null !== $v),
			default => [
				'type' => $this->type,
				'field' => $this->field,
			],
		};
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function parseValueMap(mixed $raw, string $field): ?array
	{
		if (null === $raw) {
			return null;
		}
		if (!is_array($raw)) {
			throw new \InvalidArgumentException(sprintf('Operation valueMap for "%s" must be an object/map.', $field));
		}
		if (count($raw) > self::MAX_VALUE_MAP_ENTRIES) {
			throw new \InvalidArgumentException(sprintf('Operation valueMap for "%s" exceeds maximum of %d entries.', $field, self::MAX_VALUE_MAP_ENTRIES));
		}
		$out = [];
		foreach ($raw as $k => $v) {
			$out[(string) $k] = $v;
		}

		return $out;
	}

	private static function normalizeFieldName(string $raw, string $key): string
	{
		$name = strtolower(trim($raw));
		if (1 !== preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name)) {
			throw new \InvalidArgumentException(sprintf('Operation "%s" field name "%s" is invalid.', $key, $name));
		}
		if (in_array($name, CustomContentEntryValidator::RESERVED_FIELD_NAMES, true)) {
			throw new \InvalidArgumentException(sprintf('Operation "%s" field name "%s" is reserved.', $key, $name));
		}

		return $name;
	}
}
