<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Query;

/**
 * Immutable normalized SQL query shape (zero literal values or PII).
 */
final readonly class NormalizedQueryShape
{
	/**
	 * @param list<string>                                                                             $tables
	 * @param list<array{table:string,column:string,op:string,func?:string}>                           $wherePredicates
	 * @param list<array{left_table:string,left_column:string,right_table:string,right_column:string}> $joinPredicates
	 * @param list<array{table:string,column:string,func?:string}>                                     $groupBy
	 * @param list<array{table:string,column:string,dir:string,nulls?:string,func?:string}>            $orderBy
	 * @param list<string>                                                                             $objectTypes
	 */
	public function __construct(
		public string $shapeHash,
		public string $operation,
		public string $primaryTable,
		public array $tables,
		public array $wherePredicates,
		public array $joinPredicates,
		public array $groupBy,
		public array $orderBy,
		public array $objectTypes,
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'shape_hash' => $this->shapeHash,
			'operation' => $this->operation,
			'primary_table' => $this->primaryTable,
			'tables' => $this->tables,
			'where_predicates' => $this->wherePredicates,
			'join_predicates' => $this->joinPredicates,
			'group_by' => $this->groupBy,
			'order_by' => $this->orderBy,
			'object_types' => $this->objectTypes,
		];
	}
}
