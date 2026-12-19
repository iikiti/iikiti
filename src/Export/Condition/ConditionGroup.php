<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Condition;

final readonly class ConditionGroup
{
	/**
	 * @param 'and'|'or'                         $combinator
	 * @param list<ConditionRule|ConditionGroup> $items
	 */
	public function __construct(
		public string $combinator,
		public array $items,
	) {
	}

	public function isEmpty(): bool
	{
		return [] === $this->items;
	}

	/**
	 * Returns true if every rule inside this tree references a field with a SQL expression.
	 *
	 * @param callable(string): bool $hasSqlExpression
	 */
	public function allFieldsSupportSql(callable $hasSqlExpression): bool
	{
		foreach ($this->items as $item) {
			if ($item instanceof self) {
				if (!$item->allFieldsSupportSql($hasSqlExpression)) {
					return false;
				}
				continue;
			}
			if (!$hasSqlExpression($item->field)) {
				return false;
			}
		}

		return true;
	}
}
