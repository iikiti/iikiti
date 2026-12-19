<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Condition;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportFieldType;

/**
 * Compiles a validated ConditionGroup AST into parameterized PostgreSQL DBAL
 * WHERE predicates using only server-defined sqlExpression references.
 */
final class SqlConditionCompiler
{
	/**
	 * @return array{
	 *     sql: string,
	 *     params: array<string, mixed>,
	 *     types: array<string, ParameterType|ArrayParameterType>
	 * }
	 */
	public function compile(ConditionGroup $group, ExportDatasetDefinition $dataset, string $paramPrefix = 'exp_p'): array
	{
		$fieldMap = $dataset->getFieldMap();
		$params = [];
		$types = [];
		$counter = 0;

		$sql = $this->compileGroup($group, $fieldMap, $paramPrefix, $counter, $params, $types);

		return [
			'sql' => $sql,
			'params' => $params,
			'types' => $types,
		];
	}

	/**
	 * @param array<string, ExportFieldDefinition>            $fieldMap
	 * @param array<string, mixed>                            $params
	 * @param array<string, ParameterType|ArrayParameterType> $types
	 */
	private function compileGroup(
		ConditionGroup $group,
		array $fieldMap,
		string $paramPrefix,
		int &$counter,
		array &$params,
		array &$types,
	): string {
		$parts = [];
		foreach ($group->items as $item) {
			if ($item instanceof ConditionGroup) {
				$nested = $this->compileGroup($item, $fieldMap, $paramPrefix, $counter, $params, $types);
				if ('' !== $nested) {
					$parts[] = '('.$nested.')';
				}
				continue;
			}
			$parts[] = $this->compileRule($item, $fieldMap, $paramPrefix, $counter, $params, $types);
		}

		if ([] === $parts) {
			return '';
		}

		$glue = 'or' === $group->combinator ? ' OR ' : ' AND ';

		return implode($glue, $parts);
	}

	/**
	 * @param array<string, ExportFieldDefinition>            $fieldMap
	 * @param array<string, mixed>                            $params
	 * @param array<string, ParameterType|ArrayParameterType> $types
	 */
	private function compileRule(
		ConditionRule $rule,
		array $fieldMap,
		string $paramPrefix,
		int &$counter,
		array &$params,
		array &$types,
	): string {
		$field = $fieldMap[$rule->field] ?? null;
		if (null === $field || null === $field->sqlExpression || '' === $field->sqlExpression) {
			throw new InvalidExportConditionException(sprintf('Field "%s" cannot be compiled to SQL.', $rule->field));
		}

		$col = $field->sqlExpression;
		$likeCol = $field->sqlCastTextForLike ? sprintf('CAST(%s AS TEXT)', $col) : $col;

		if (ConditionOperator::IsEmpty === $rule->operator) {
			return match ($field->type) {
				ExportFieldType::String, ExportFieldType::Enum => sprintf("(%s IS NULL OR %s = '')", $col, $col),
				default => sprintf('%s IS NULL', $col),
			};
		}

		if (ConditionOperator::IsNotEmpty === $rule->operator) {
			return match ($field->type) {
				ExportFieldType::String, ExportFieldType::Enum => sprintf("(%s IS NOT NULL AND %s <> '')", $col, $col),
				default => sprintf('%s IS NOT NULL', $col),
			};
		}

		// Date-only values expand to half-open UTC day boundaries [dayStart, nextDayStart)
		// so fractional seconds are never lost and lt/gt behave intuitively.
		if ($rule->dateOnly && ExportFieldType::Datetime === $field->type && is_string($rule->value)) {
			$dayStartStr = substr($rule->value, 0, 10).' 00:00:00';
			$nextDayStartStr = new \DateTimeImmutable($dayStartStr, new \DateTimeZone('UTC'))->
				modify('+1 day')->
				format('Y-m-d H:i:s');

			if (ConditionOperator::Eq === $rule->operator || ConditionOperator::Neq === $rule->operator) {
				$dayStart = $this->nextParam($paramPrefix, $counter);
				$nextDay = $this->nextParam($paramPrefix, $counter);
				$params[$dayStart] = $dayStartStr;
				$params[$nextDay] = $nextDayStartStr;
				$types[$dayStart] = ParameterType::STRING;
				$types[$nextDay] = ParameterType::STRING;

				if (ConditionOperator::Eq === $rule->operator) {
					return sprintf('(%s >= :%s AND %s < :%s)', $col, $dayStart, $col, $nextDay);
				}

				return sprintf('(%s IS NULL OR %s < :%s OR %s >= :%s)', $col, $col, $dayStart, $col, $nextDay);
			}

			$paramName = $this->nextParam($paramPrefix, $counter);
			$types[$paramName] = ParameterType::STRING;

			return match ($rule->operator) {
				ConditionOperator::Lt => (static function () use ($col, $paramName, $dayStartStr, &$params): string {
					$params[$paramName] = $dayStartStr;

					return sprintf('%s < :%s', $col, $paramName);
				})(),
				ConditionOperator::Lte => (static function () use ($col, $paramName, $nextDayStartStr, &$params): string {
					$params[$paramName] = $nextDayStartStr;

					return sprintf('%s < :%s', $col, $paramName);
				})(),
				ConditionOperator::Gte => (static function () use ($col, $paramName, $dayStartStr, &$params): string {
					$params[$paramName] = $dayStartStr;

					return sprintf('%s >= :%s', $col, $paramName);
				})(),
				ConditionOperator::Gt => (static function () use ($col, $paramName, $nextDayStartStr, &$params): string {
					$params[$paramName] = $nextDayStartStr;

					return sprintf('%s >= :%s', $col, $paramName);
				})(),
				default => throw new InvalidExportConditionException(sprintf('Unsupported date-only operator "%s".', $rule->operator->value)),
			};
		}

		if (ConditionOperator::In === $rule->operator || ConditionOperator::NotIn === $rule->operator) {
			$paramName = $this->nextParam($paramPrefix, $counter);
			$params[$paramName] = $rule->value;
			$types[$paramName] = match ($field->type) {
				ExportFieldType::Int => ArrayParameterType::INTEGER,
				default => ArrayParameterType::STRING,
			};

			if (ConditionOperator::In === $rule->operator) {
				return sprintf('%s IN (:%s)', $col, $paramName);
			}

			return sprintf('(%s IS NULL OR %s NOT IN (:%s))', $col, $col, $paramName);
		}

		$paramName = $this->nextParam($paramPrefix, $counter);

		if (in_array($rule->operator, [ConditionOperator::Contains, ConditionOperator::NotContains, ConditionOperator::StartsWith, ConditionOperator::EndsWith], true)) {
			$escaped = self::escapeLike((string) $rule->value);
			$params[$paramName] = match ($rule->operator) {
				ConditionOperator::Contains, ConditionOperator::NotContains => '%'.$escaped.'%',
				ConditionOperator::StartsWith => $escaped.'%',
				ConditionOperator::EndsWith => '%'.$escaped,
			};
			$types[$paramName] = ParameterType::STRING;

			if (ConditionOperator::NotContains === $rule->operator) {
				return sprintf("(%s IS NULL OR %s NOT ILIKE :%s ESCAPE '\\')", $likeCol, $likeCol, $paramName);
			}

			return sprintf("%s ILIKE :%s ESCAPE '\\'", $likeCol, $paramName);
		}

		$params[$paramName] = $rule->value;
		$types[$paramName] = match ($field->type) {
			ExportFieldType::Int => ParameterType::INTEGER,
			ExportFieldType::Bool => ParameterType::BOOLEAN,
			default => ParameterType::STRING,
		};

		return match ($rule->operator) {
			ConditionOperator::Eq => sprintf('%s = :%s', $col, $paramName),
			ConditionOperator::Neq => sprintf('(%s IS NULL OR %s <> :%s)', $col, $col, $paramName),
			ConditionOperator::Gt => sprintf('%s > :%s', $col, $paramName),
			ConditionOperator::Gte => sprintf('%s >= :%s', $col, $paramName),
			ConditionOperator::Lt => sprintf('%s < :%s', $col, $paramName),
			ConditionOperator::Lte => sprintf('%s <= :%s', $col, $paramName),
		};
	}

	private function nextParam(string $prefix, int &$counter): string
	{
		return $prefix.($counter++);
	}

	public static function escapeLike(string $value): string
	{
		return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
	}
}
