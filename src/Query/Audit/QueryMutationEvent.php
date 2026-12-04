<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Audit;

use iikiti\CMS\Query\QueryType;
use iikiti\CMS\Query\Table\TableDefinition;

/**
 * Carries structured metadata about a completed QueryBuilder mutation
 * (INSERT, UPDATE, or DELETE) for automatic audit logging and cache invalidation.
 */
final readonly class QueryMutationEvent
{
	/**
	 * @param array<string, mixed>|null $values
	 */
	public function __construct(
		public TableDefinition $table,
		public QueryType $queryType,
		public int $affectedRows,
		public ?array $values = null,
		public int|string|null $recordId = null,
		public ?string $summary = null,
	) {
	}
}
