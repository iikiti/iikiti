<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Query;

/**
 * Immutable row returned by {@see RegisteredTableQuerySource} for safe field
 * resolution in {@see QueryFieldCatalog}.
 */
final readonly class RegisteredTableRow
{
	/**
	 * @param array<string, mixed> $columns
	 */
	public function __construct(
		public string $table,
		public array $columns,
	) {
	}

	public function has(string $column): bool
	{
		return array_key_exists($column, $this->columns);
	}

	public function get(string $column): mixed
	{
		return $this->columns[$column] ?? null;
	}
}
