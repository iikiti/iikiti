<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Condition;

use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportFieldType;

final class ConditionTreeParser
{
	public const int MAX_DEPTH = 3;
	public const int MAX_RULES = 50;
	public const int MAX_GROUPS = 50;
	public const int MAX_IN_VALUES = 200;

	/**
	 * Parses and strictly validates a JSON-decoded condition tree against the
	 * dataset's filterable field allowlist.
	 *
	 * @param array<string, mixed>|null $raw
	 */
	public function parse(?array $raw, ExportDatasetDefinition $dataset): ?ConditionGroup
	{
		if (null === $raw || [] === $raw) {
			return null;
		}

		$ruleCount = 0;
		$groupCount = 0;
		$group = $this->parseGroup($raw, $dataset->getFieldMap(), 1, $ruleCount, $groupCount);

		return $group->isEmpty() ? null : $group;
	}

	/**
	 * @param array<string, mixed>                 $node
	 * @param array<string, ExportFieldDefinition> $fieldMap
	 */
	private function parseGroup(array $node, array $fieldMap, int $depth, int &$ruleCount, int &$groupCount): ConditionGroup
	{
		++$groupCount;
		if ($groupCount > self::MAX_GROUPS) {
			throw new InvalidExportConditionException(sprintf('Condition tree exceeds the maximum of %d groups.', self::MAX_GROUPS));
		}
		if ($depth > self::MAX_DEPTH) {
			throw new InvalidExportConditionException(sprintf('Condition nesting depth exceeds the maximum of %d levels.', self::MAX_DEPTH));
		}

		$rawCombinator = $node['combinator'] ?? 'and';
		if (!is_string($rawCombinator)) {
			throw new InvalidExportConditionException('Condition group combinator must be "and" or "or".');
		}
		$combinator = strtolower(trim($rawCombinator));
		if ('and' !== $combinator && 'or' !== $combinator) {
			throw new InvalidExportConditionException(sprintf('Invalid combinator "%s". Use "and" or "or".', $rawCombinator));
		}

		$rawItems = $node['items'] ?? $node['rules'] ?? [];
		if (!is_array($rawItems)) {
			throw new InvalidExportConditionException('Condition group items must be a list.');
		}

		$items = [];
		foreach ($rawItems as $item) {
			if (!is_array($item)) {
				throw new InvalidExportConditionException('Each condition item must be an object.');
			}

			if (array_key_exists('combinator', $item) || array_key_exists('items', $item) || array_key_exists('rules', $item)) {
				$nested = $this->parseGroup($item, $fieldMap, $depth + 1, $ruleCount, $groupCount);
				if (!$nested->isEmpty()) {
					$items[] = $nested;
				}
				continue;
			}

			$items[] = $this->parseRule($item, $fieldMap, $ruleCount);
		}

		return new ConditionGroup($combinator, $items);
	}

	/**
	 * @param array<string, mixed>                 $node
	 * @param array<string, ExportFieldDefinition> $fieldMap
	 */
	private function parseRule(array $node, array $fieldMap, int &$ruleCount): ConditionRule
	{
		++$ruleCount;
		if ($ruleCount > self::MAX_RULES) {
			throw new InvalidExportConditionException(sprintf('Condition tree exceeds the maximum of %d rules.', self::MAX_RULES));
		}

		$fieldKey = $node['field'] ?? null;
		if (!is_string($fieldKey) || '' === trim($fieldKey)) {
			throw new InvalidExportConditionException('Each condition rule must specify a field.');
		}
		$fieldKey = trim($fieldKey);

		if (!isset($fieldMap[$fieldKey])) {
			throw new InvalidExportConditionException(sprintf('Unknown field "%s".', $fieldKey));
		}

		$field = $fieldMap[$fieldKey];
		if (!$field->filterable) {
			throw new InvalidExportConditionException(sprintf('Field "%s" is not filterable.', $fieldKey));
		}

		$rawOperator = $node['operator'] ?? null;
		if (!is_string($rawOperator)) {
			throw new InvalidExportConditionException(sprintf('Condition rule for "%s" must specify an operator.', $fieldKey));
		}
		$operator = ConditionOperator::tryFrom(strtolower(trim($rawOperator)));
		if (null === $operator) {
			throw new InvalidExportConditionException(sprintf('Unknown operator "%s" for field "%s".', $rawOperator, $fieldKey));
		}

		$allowed = ConditionOperator::allowedForType($field->type);
		if (!in_array($operator, $allowed, true)) {
			throw new InvalidExportConditionException(sprintf('Operator "%s" is not allowed for field "%s" (%s).', $operator->value, $fieldKey, $field->type->value));
		}

		if ($operator->isUnary()) {
			return new ConditionRule($fieldKey, $operator);
		}

		$rawValue = $node['value'] ?? null;
		$dateOnly = false;

		if ($operator->expectsArray()) {
			$normalized = $this->normalizeArrayValue($rawValue, $field);

			return new ConditionRule($fieldKey, $operator, $normalized);
		}

		$normalized = $this->normalizeScalarValue($rawValue, $field, $operator, $dateOnly);

		return new ConditionRule($fieldKey, $operator, $normalized, $dateOnly);
	}

	/**
	 * @return list<string|int|float|bool>
	 */
	private function normalizeArrayValue(mixed $rawValue, ExportFieldDefinition $field): array
	{
		if (is_string($rawValue)) {
			$parts = array_values(array_filter(array_map('trim', explode(',', $rawValue)), static fn (string $s): bool => '' !== $s));
			$rawList = $parts;
		} elseif (is_array($rawValue)) {
			$rawList = array_values($rawValue);
		} else {
			throw new InvalidExportConditionException(sprintf('Operator requires a list of values for field "%s".', $field->key));
		}

		if ([] === $rawList) {
			throw new InvalidExportConditionException(sprintf('At least one value is required for field "%s".', $field->key));
		}
		if (count($rawList) > self::MAX_IN_VALUES) {
			throw new InvalidExportConditionException(sprintf('Too many values for field "%s" (max %d).', $field->key, self::MAX_IN_VALUES));
		}

		$out = [];
		$dummyDateOnly = false;
		foreach ($rawList as $entry) {
			$out[] = $this->normalizeScalarValue($entry, $field, ConditionOperator::Eq, $dummyDateOnly);
		}

		return $out;
	}

	private function normalizeScalarValue(
		mixed $rawValue,
		ExportFieldDefinition $field,
		ConditionOperator $operator,
		bool &$dateOnly,
	): string|int|float|bool {
		if (null === $rawValue || is_array($rawValue) || is_object($rawValue)) {
			throw new InvalidExportConditionException(sprintf('Invalid value for field "%s".', $field->key));
		}

		return match ($field->type) {
			ExportFieldType::String => $this->normalizeString($rawValue, $field->key),
			ExportFieldType::Enum => $this->normalizeEnum($rawValue, $field),
			ExportFieldType::Int => $this->normalizeInt($rawValue, $field->key),
			ExportFieldType::Float => $this->normalizeFloat($rawValue, $field->key),
			ExportFieldType::Bool => $this->normalizeBool($rawValue, $field->key),
			ExportFieldType::Datetime => $this->normalizeDatetime($rawValue, $field->key, $operator, $dateOnly),
		};
	}

	private function normalizeString(mixed $rawValue, string $fieldKey): string
	{
		if (is_bool($rawValue)) {
			return $rawValue ? 'true' : 'false';
		}

		$str = (string) $rawValue;
		if (mb_strlen($str, 'UTF-8') > 500) {
			throw new InvalidExportConditionException(sprintf('Value for field "%s" exceeds 500 characters.', $fieldKey));
		}

		return $str;
	}

	private function normalizeEnum(mixed $rawValue, ExportFieldDefinition $field): string
	{
		$str = trim((string) $rawValue);
		if ([] !== $field->enumValues && !in_array($str, $field->enumValues, true)) {
			throw new InvalidExportConditionException(sprintf('Value "%s" is not valid for field "%s".', $str, $field->key));
		}

		return $str;
	}

	private function normalizeInt(mixed $rawValue, string $fieldKey): int
	{
		if (is_int($rawValue)) {
			return $rawValue;
		}
		if (is_string($rawValue) && 1 === preg_match('/^-?\d+$/', trim($rawValue))) {
			return (int) trim($rawValue);
		}
		if (is_float($rawValue) && is_finite($rawValue) && floor($rawValue) === $rawValue) {
			return (int) $rawValue;
		}

		throw new InvalidExportConditionException(sprintf('Field "%s" expects an integer value.', $fieldKey));
	}

	private function normalizeFloat(mixed $rawValue, string $fieldKey): float
	{
		if (is_int($rawValue) || (is_float($rawValue) && is_finite($rawValue))) {
			return (float) $rawValue;
		}
		if (is_string($rawValue) && is_numeric(trim($rawValue))) {
			$val = (float) trim($rawValue);
			if (is_finite($val)) {
				return $val;
			}
		}

		throw new InvalidExportConditionException(sprintf('Field "%s" expects a numeric value.', $fieldKey));
	}

	private function normalizeBool(mixed $rawValue, string $fieldKey): bool
	{
		if (is_bool($rawValue)) {
			return $rawValue;
		}
		if (is_int($rawValue) && (0 === $rawValue || 1 === $rawValue)) {
			return 1 === $rawValue;
		}
		if (is_string($rawValue)) {
			$lower = strtolower(trim($rawValue));
			if (in_array($lower, ['true', '1', 'yes'], true)) {
				return true;
			}
			if (in_array($lower, ['false', '0', 'no'], true)) {
				return false;
			}
		}

		throw new InvalidExportConditionException(sprintf('Field "%s" expects a boolean value.', $fieldKey));
	}

	private function normalizeDatetime(mixed $rawValue, string $fieldKey, ConditionOperator $operator, bool &$dateOnly): string
	{
		if (!is_string($rawValue) || '' === trim($rawValue)) {
			throw new InvalidExportConditionException(sprintf('Field "%s" expects a valid date or timestamp.', $fieldKey));
		}

		$trimmed = trim($rawValue);
		$utc = new \DateTimeZone('UTC');

		if (1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
			$dateOnly = true;
			$parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $utc);
			if (false === $parsed || $parsed->format('Y-m-d') !== $trimmed) {
				throw new InvalidExportConditionException(sprintf('Invalid date "%s" for field "%s".', $trimmed, $fieldKey));
			}

			// Canonical UTC day start; compiler & evaluator expand to half-open
			// [dayStart, nextDayStart) bounds for all 6 comparison operators.
			return $parsed->setTime(0, 0, 0)->format('Y-m-d H:i:s');
		}

		try {
			$parsed = new \DateTimeImmutable($trimmed, $utc);
		} catch (\DateMalformedStringException) {
			throw new InvalidExportConditionException(sprintf('Invalid datetime "%s" for field "%s".', $trimmed, $fieldKey));
		}

		return $parsed->setTimezone($utc)->format('Y-m-d H:i:s');
	}
}
