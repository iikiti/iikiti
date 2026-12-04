<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

use iikiti\CMS\Query\Identifier\Column;

/**
 * Metadata describing a single column of a registered database table.
 */
final readonly class TableColumnDefinition
{
	public string $label;
	public bool $filterable;
	public bool $sortable;
	public bool $selectable;
	public bool $exportable;

	public function __construct(
		public string $name,
		public string $type = 'string',
		string $label = '',
		bool $filterable = false,
		bool $sortable = false,
		bool $selectable = false,
		public bool $sensitive = false,
		bool $exportable = true,
	) {
		Column::assertValid($name);
		if (str_contains($name, '.')) {
			throw new \InvalidArgumentException(sprintf('Table column name "%s" must be unqualified.', $name));
		}

		$this->label = '' !== trim($label) ? $label : ucfirst(str_replace('_', ' ', $name));
		// Sensitive columns are never exportable, selectable, filterable, or sortable.
		$this->filterable = !$sensitive && $filterable;
		$this->sortable = !$sensitive && $sortable;
		$this->selectable = !$sensitive && $selectable;
		$this->exportable = !$sensitive && $exportable;
	}

	/**
	 * @return array{
	 *     name: string,
	 *     type: string,
	 *     label: string,
	 *     filterable: bool,
	 *     sortable: bool,
	 *     selectable: bool,
	 *     sensitive: bool,
	 *     exportable: bool
	 * }
	 */
	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'type' => $this->type,
			'label' => $this->label,
			'filterable' => $this->filterable,
			'sortable' => $this->sortable,
			'selectable' => $this->selectable,
			'sensitive' => $this->sensitive,
			'exportable' => $this->exportable,
		];
	}

	/**
	 * @param array{
	 *     name: string,
	 *     type: string,
	 *     label: string,
	 *     filterable: bool,
	 *     sortable: bool,
	 *     selectable: bool,
	 *     sensitive: bool,
	 *     exportable: bool
	 * } $data
	 */
	public static function fromArray(array $data): self
	{
		return new self(
			name: $data['name'],
			type: $data['type'],
			label: $data['label'],
			filterable: $data['filterable'],
			sortable: $data['sortable'],
			selectable: $data['selectable'],
			sensitive: $data['sensitive'],
			exportable: $data['exportable'],
		);
	}
}
