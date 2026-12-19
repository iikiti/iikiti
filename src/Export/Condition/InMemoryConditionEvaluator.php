<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Condition;

use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportFieldType;

/**
 * Evaluates a validated ConditionGroup AST against an associative row map,
 * matching SqlConditionCompiler semantics for property-backed or computed fields.
 */
final class InMemoryConditionEvaluator
{
	/**
	 * @param array<string, mixed> $row
	 */
	public function matches(ConditionGroup $group, array $row, ExportDatasetDefinition $dataset): bool
	{
		if ($group->isEmpty()) {
			return true;
		}

		$fieldMap = $dataset->getFieldMap();

		return $this->evaluateGroup($group, $row, $fieldMap);
	}

	/**
	 * @param array<string, mixed>                 $row
	 * @param array<string, ExportFieldDefinition> $fieldMap
	 */
	private function evaluateGroup(ConditionGroup $group, array $row, array $fieldMap): bool
	{
		if ('or' === $group->combinator) {
			foreach ($group->items as $item) {
				$hit = $item instanceof ConditionGroup ?
					$this->evaluateGroup($item, $row, $fieldMap) :
					$this->evaluateRule($item, $row, $fieldMap);
				if ($hit) {
					return true;
				}
			}

			return false;
		}

		foreach ($group->items as $item) {
			$hit = $item instanceof ConditionGroup ?
				$this->evaluateGroup($item, $row, $fieldMap) :
				$this->evaluateRule($item, $row, $fieldMap);
			if (!$hit) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed>                 $row
	 * @param array<string, ExportFieldDefinition> $fieldMap
	 */
	private function evaluateRule(ConditionRule $rule, array $row, array $fieldMap): bool
	{
		$field = $fieldMap[$rule->field] ?? null;
		if (null === $field) {
			return false;
		}

		$actual = $row[$rule->field] ?? null;
		$isEmpty = match ($field->type) {
			ExportFieldType::String, ExportFieldType::Enum => null === $actual || (is_string($actual) && '' === $actual) || (is_array($actual) && [] === $actual),
			default => null === $actual,
		};

		if (ConditionOperator::IsEmpty === $rule->operator) {
			return $isEmpty;
		}
		if (ConditionOperator::IsNotEmpty === $rule->operator) {
			return !$isEmpty;
		}

		// Match SQL NULL semantics: unparseable/empty datetime values behave as NULL.
		if (ExportFieldType::Datetime === $field->type && null === $this->toTimestamp($actual)) {
			$actual = null;
		}

		if (ConditionOperator::Neq === $rule->operator || ConditionOperator::NotContains === $rule->operator || ConditionOperator::NotIn === $rule->operator) {
			if (null === $actual) {
				return true;
			}
		} elseif (null === $actual) {
			return false;
		}

		$actualStr = is_array($actual) ?
			implode(', ', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $actual)) :
			(is_bool($actual) ? ($actual ? 'true' : 'false') : (string) $actual);

		if (in_array($rule->operator, [ConditionOperator::Contains, ConditionOperator::NotContains, ConditionOperator::StartsWith, ConditionOperator::EndsWith], true)) {
			$needle = (string) $rule->value;
			$haystackLower = mb_strtolower($actualStr, 'UTF-8');
			$needleLower = mb_strtolower($needle, 'UTF-8');

			return match ($rule->operator) {
				ConditionOperator::Contains => str_contains($haystackLower, $needleLower),
				ConditionOperator::NotContains => !str_contains($haystackLower, $needleLower),
				ConditionOperator::StartsWith => str_starts_with($haystackLower, $needleLower),
				ConditionOperator::EndsWith => str_ends_with($haystackLower, $needleLower),
			};
		}

		if (ConditionOperator::In === $rule->operator || ConditionOperator::NotIn === $rule->operator) {
			$list = is_array($rule->value) ? $rule->value : [];
			$matched = false;
			foreach ($list as $candidate) {
				if ($this->valuesEqual($actual, $candidate, $field->type)) {
					$matched = true;
					break;
				}
			}

			return ConditionOperator::In === $rule->operator ? $matched : !$matched;
		}

		if ($rule->dateOnly && ExportFieldType::Datetime === $field->type && is_string($rule->value)) {
			$actualTs = $this->toTimestamp($actual);
			if (null === $actualTs) {
				return ConditionOperator::Neq === $rule->operator;
			}
			$dayStartTs = new \DateTimeImmutable(substr($rule->value, 0, 10).' 00:00:00', new \DateTimeZone('UTC'))->getTimestamp();
			$nextDayStartTs = new \DateTimeImmutable(substr($rule->value, 0, 10).' 00:00:00', new \DateTimeZone('UTC'))->modify('+1 day')->getTimestamp();

			return match ($rule->operator) {
				ConditionOperator::Eq => $actualTs >= $dayStartTs && $actualTs < $nextDayStartTs,
				ConditionOperator::Neq => $actualTs < $dayStartTs || $actualTs >= $nextDayStartTs,
				ConditionOperator::Lt => $actualTs < $dayStartTs,
				ConditionOperator::Lte => $actualTs < $nextDayStartTs,
				ConditionOperator::Gte => $actualTs >= $dayStartTs,
				ConditionOperator::Gt => $actualTs >= $nextDayStartTs,
			};
		}

		return match ($rule->operator) {
			ConditionOperator::Eq => $this->valuesEqual($actual, $rule->value, $field->type),
			ConditionOperator::Neq => !$this->valuesEqual($actual, $rule->value, $field->type),
			ConditionOperator::Gt => $this->compare($actual, $rule->value, $field->type) > 0,
			ConditionOperator::Gte => $this->compare($actual, $rule->value, $field->type) >= 0,
			ConditionOperator::Lt => $this->compare($actual, $rule->value, $field->type) < 0,
			ConditionOperator::Lte => $this->compare($actual, $rule->value, $field->type) <= 0,
		};
	}

	private function valuesEqual(mixed $actual, mixed $expected, ExportFieldType $type): bool
	{
		return match ($type) {
			ExportFieldType::Int => (int) $actual === (int) $expected,
			ExportFieldType::Float => abs((float) $actual - (float) $expected) < 1e-9,
			ExportFieldType::Bool => $this->toBool($actual) === $this->toBool($expected),
			ExportFieldType::Datetime => $this->toTimestamp($actual) === $this->toTimestamp($expected),
			default => (string) $actual === (string) $expected,
		};
	}

	private function compare(mixed $actual, mixed $expected, ExportFieldType $type): int
	{
		return match ($type) {
			ExportFieldType::Int => (int) $actual <=> (int) $expected,
			ExportFieldType::Float => (float) $actual <=> (float) $expected,
			ExportFieldType::Datetime => ($this->toTimestamp($actual) ?? PHP_INT_MIN) <=> ($this->toTimestamp($expected) ?? PHP_INT_MIN),
			default => strcmp((string) $actual, (string) $expected),
		};
	}

	private function toBool(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return 0 !== $value;
		}

		return in_array(strtolower(trim((string) $value)), ['true', '1', 'yes'], true);
	}

	private function toTimestamp(mixed $value): ?int
	{
		if ($value instanceof \DateTimeInterface) {
			return $value->getTimestamp();
		}
		if (!is_string($value) || '' === trim($value)) {
			return null;
		}

		try {
			return new \DateTimeImmutable(trim($value), new \DateTimeZone('UTC'))->getTimestamp();
		} catch (\DateMalformedStringException) {
			return null;
		}
	}
}
