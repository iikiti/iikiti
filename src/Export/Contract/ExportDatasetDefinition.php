<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Contract;

final readonly class ExportDatasetDefinition
{
	/**
	 * @param list<ExportFieldDefinition> $fields
	 */
	public function __construct(
		public string $key,
		public string $label,
		public string $group,
		public string $description,
		public ?string $pluginSlug,
		public string $requiredPermission,
		public bool $siteScoped,
		public array $fields,
		public int $maxRows = 50000,
		public bool $supportsSelection = true,
		public string $selectionKeyLabel = 'ID',
	) {
	}

	public function getField(string $key): ?ExportFieldDefinition
	{
		foreach ($this->fields as $field) {
			if ($field->key === $key) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * @return array<string, ExportFieldDefinition>
	 */
	public function getFieldMap(): array
	{
		$map = [];
		foreach ($this->fields as $field) {
			$map[$field->key] = $field;
		}

		return $map;
	}

	/**
	 * Resolves requested column keys against the dataset allowlist.
	 * Defaults to all defaultSelected fields when none are requested.
	 *
	 * @param list<string> $requestedColumns
	 *
	 * @return list<ExportFieldDefinition>
	 */
	public function resolveSelectedFields(array $requestedColumns): array
	{
		if ([] === $requestedColumns) {
			$defaults = array_values(array_filter(
				$this->fields,
				static fn (ExportFieldDefinition $f): bool => $f->defaultSelected,
			));

			return [] !== $defaults ? $defaults : $this->fields;
		}

		$map = $this->getFieldMap();
		$resolved = [];
		$seen = [];
		foreach ($requestedColumns as $key) {
			if (!isset($map[$key]) || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$resolved[] = $map[$key];
		}

		if ([] === $resolved) {
			throw new \InvalidArgumentException('At least one valid export column must be selected.');
		}

		return $resolved;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toPublicArray(): array
	{
		return [
			'key' => $this->key,
			'label' => $this->label,
			'group' => $this->group,
			'description' => $this->description,
			'pluginSlug' => $this->pluginSlug,
			'siteScoped' => $this->siteScoped,
			'maxRows' => $this->maxRows,
			'supportsSelection' => $this->supportsSelection,
			'selectionKeyLabel' => $this->selectionKeyLabel,
			'fields' => array_map(
				static fn (ExportFieldDefinition $f): array => $f->toPublicArray(),
				$this->fields,
			),
		];
	}
}
