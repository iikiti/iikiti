<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Condition;

use iikiti\CMS\Export\Contract\ExportFieldType;

enum ConditionOperator: string
{
	case Eq = 'eq';
	case Neq = 'neq';
	case Contains = 'contains';
	case NotContains = 'not_contains';
	case StartsWith = 'starts_with';
	case EndsWith = 'ends_with';
	case Gt = 'gt';
	case Gte = 'gte';
	case Lt = 'lt';
	case Lte = 'lte';
	case In = 'in';
	case NotIn = 'not_in';
	case IsEmpty = 'is_empty';
	case IsNotEmpty = 'is_not_empty';

	/**
	 * @return list<self>
	 */
	public static function allowedForType(ExportFieldType $type): array
	{
		return match ($type) {
			ExportFieldType::String => [
				self::Eq,
				self::Neq,
				self::Contains,
				self::NotContains,
				self::StartsWith,
				self::EndsWith,
				self::In,
				self::NotIn,
				self::IsEmpty,
				self::IsNotEmpty,
			],
			ExportFieldType::Int, ExportFieldType::Float => [
				self::Eq,
				self::Neq,
				self::Gt,
				self::Gte,
				self::Lt,
				self::Lte,
				self::In,
				self::NotIn,
				self::IsEmpty,
				self::IsNotEmpty,
			],
			ExportFieldType::Datetime => [
				self::Eq,
				self::Neq,
				self::Gt,
				self::Gte,
				self::Lt,
				self::Lte,
				self::IsEmpty,
				self::IsNotEmpty,
			],
			ExportFieldType::Bool => [
				self::Eq,
				self::Neq,
				self::IsEmpty,
				self::IsNotEmpty,
			],
			ExportFieldType::Enum => [
				self::Eq,
				self::Neq,
				self::In,
				self::NotIn,
				self::IsEmpty,
				self::IsNotEmpty,
			],
		};
	}

	public function isUnary(): bool
	{
		return self::IsEmpty === $this || self::IsNotEmpty === $this;
	}

	public function expectsArray(): bool
	{
		return self::In === $this || self::NotIn === $this;
	}

	public function label(): string
	{
		return match ($this) {
			self::Eq => 'equals',
			self::Neq => 'does not equal',
			self::Contains => 'contains',
			self::NotContains => 'does not contain',
			self::StartsWith => 'starts with',
			self::EndsWith => 'ends with',
			self::Gt => 'greater than',
			self::Gte => 'at least',
			self::Lt => 'less than',
			self::Lte => 'at most',
			self::In => 'is one of',
			self::NotIn => 'is not one of',
			self::IsEmpty => 'is empty',
			self::IsNotEmpty => 'is not empty',
		};
	}
}
