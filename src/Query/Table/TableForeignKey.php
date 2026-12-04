<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

use iikiti\CMS\Query\Identifier\Column;

/**
 * Declares a foreign-key column on a registered table for Site Transfer remapping
 * and topological export ordering.
 *
 * Supported $targetType values:
 * - `'object'`                  — any DbObject ID mapped in `site_transfer_object_map`
 * - `<DbObject class-string>`   — a specific DbObject subclass FQCN
 * - `'table:<table_name>'`      — another registered table mapped in `site_transfer_table_row_map`
 */
final readonly class TableForeignKey
{
	public function __construct(
		public string $column,
		public string $targetType,
		public bool $nullable = true,
	) {
		Column::assertValid($column);
		if (str_contains($column, '.')) {
			throw new \InvalidArgumentException(sprintf('Foreign key column "%s" must be unqualified.', $column));
		}
		if ('' === trim($targetType)) {
			throw new \InvalidArgumentException('Foreign key targetType must be non-empty.');
		}
	}

	public function getTargetTableName(): ?string
	{
		if (!str_starts_with($this->targetType, 'table:')) {
			return null;
		}

		$table = substr($this->targetType, 6);

		return '' !== $table ? $table : null;
	}

	/**
	 * @return array{column: string, targetType: string, nullable: bool}
	 */
	public function toArray(): array
	{
		return [
			'column' => $this->column,
			'targetType' => $this->targetType,
			'nullable' => $this->nullable,
		];
	}

	/**
	 * @param array{column: string, targetType: string, nullable: bool} $data
	 */
	public static function fromArray(array $data): self
	{
		return new self(
			column: $data['column'],
			targetType: $data['targetType'],
			nullable: $data['nullable'],
		);
	}
}
