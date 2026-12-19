<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Condition;

final readonly class ConditionRule
{
	public function __construct(
		public string $field,
		public ConditionOperator $operator,
		public mixed $value = null,
		public bool $dateOnly = false,
	) {
	}
}
