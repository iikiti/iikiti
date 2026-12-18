<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Dto;

final readonly class ImportMapping
{
	/**
	 * @param array<string, array{
	 *     enabled?: bool,
	 *     targetType?: string,
	 *     contentTypeSlug?: ?string,
	 *     fields?: array<string, string>,
	 *     upsertMatchProperty?: ?string,
	 *     preserveHierarchy?: bool
	 * }> $typeMappings
	 * @param array<string, array{
	 *     enabled?: bool,
	 *     targetSlug?: string,
	 *     label?: string,
	 *     hierarchical?: bool,
	 *     objectTypes?: list<string>
	 * }> $taxonomyMappings
	 * @param array<string, string> $columnMappings Used by flat-table drivers such as CSV.
	 */
	public function __construct(
		public array $typeMappings = [],
		public array $taxonomyMappings = [],
		public array $columnMappings = [],
	) {
	}

	/** @param array<string, mixed> $raw */
	public static function fromArray(array $raw): self
	{
		$typeMappings = [];
		foreach (is_array($raw['typeMappings'] ?? null) ? $raw['typeMappings'] : [] as $sourceType => $cfg) {
			if (!is_string($sourceType) || !is_array($cfg)) {
				continue;
			}
			$fields = [];
			foreach (is_array($cfg['fields'] ?? null) ? $cfg['fields'] : [] as $src => $dst) {
				if (is_string($src) && is_string($dst) && '' !== $dst) {
					$fields[$src] = $dst;
				}
			}
			$typeMappings[$sourceType] = [
				'enabled' => array_key_exists('enabled', $cfg) ? (bool) $cfg['enabled'] : true,
				'targetType' => is_string($cfg['targetType'] ?? null) ? $cfg['targetType'] : 'page',
				'contentTypeSlug' => is_string($cfg['contentTypeSlug'] ?? null) && '' !== trim($cfg['contentTypeSlug']) ? trim($cfg['contentTypeSlug']) : null,
				'fields' => $fields,
				'upsertMatchProperty' => is_string($cfg['upsertMatchProperty'] ?? null) && '' !== trim($cfg['upsertMatchProperty']) ? trim($cfg['upsertMatchProperty']) : null,
				'preserveHierarchy' => array_key_exists('preserveHierarchy', $cfg) ? (bool) $cfg['preserveHierarchy'] : true,
			];
		}

		$taxonomyMappings = [];
		foreach (is_array($raw['taxonomyMappings'] ?? null) ? $raw['taxonomyMappings'] : [] as $sourceTax => $cfg) {
			if (!is_string($sourceTax) || !is_array($cfg)) {
				continue;
			}
			$objectTypes = [];
			foreach (is_array($cfg['objectTypes'] ?? null) ? $cfg['objectTypes'] : [] as $ot) {
				if (is_string($ot) && '' !== trim($ot)) {
					$objectTypes[] = trim($ot);
				}
			}
			$taxonomyMappings[$sourceTax] = [
				'enabled' => array_key_exists('enabled', $cfg) ? (bool) $cfg['enabled'] : true,
				'targetSlug' => is_string($cfg['targetSlug'] ?? null) && '' !== trim($cfg['targetSlug']) ? trim($cfg['targetSlug']) : self::slugify($sourceTax),
				'label' => is_string($cfg['label'] ?? null) && '' !== trim($cfg['label']) ? trim($cfg['label']) : ucfirst($sourceTax),
				'hierarchical' => $cfg['hierarchical'] ?? false,
				'objectTypes' => $objectTypes,
			];
		}

		$columnMappings = [];
		foreach (is_array($raw['columnMappings'] ?? null) ? $raw['columnMappings'] : [] as $src => $dst) {
			if (is_string($src) && is_string($dst) && '' !== trim($dst)) {
				$columnMappings[$src] = trim($dst);
			}
		}

		return new self(
			typeMappings: $typeMappings,
			taxonomyMappings: $taxonomyMappings,
			columnMappings: $columnMappings,
		);
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'typeMappings' => $this->typeMappings,
			'taxonomyMappings' => $this->taxonomyMappings,
			'columnMappings' => $this->columnMappings,
		];
	}

	/**
	 * @return array{
	 *     enabled: bool,
	 *     targetType: string,
	 *     contentTypeSlug: ?string,
	 *     fields: array<string, string>,
	 *     upsertMatchProperty: ?string,
	 *     preserveHierarchy: bool
	 * }
	 */
	public function targetFor(string $sourceType): array
	{
		$cfg = $this->typeMappings[$sourceType] ?? null;
		if (null === $cfg) {
			return [
				'enabled' => true,
				'targetType' => 'page',
				'contentTypeSlug' => null,
				'fields' => [],
				'upsertMatchProperty' => null,
				'preserveHierarchy' => true,
			];
		}

		return [
			'enabled' => $cfg['enabled'] ?? true,
			'targetType' => $cfg['targetType'] ?? 'page',
			'contentTypeSlug' => $cfg['contentTypeSlug'] ?? null,
			'fields' => $cfg['fields'] ?? [],
			'upsertMatchProperty' => $cfg['upsertMatchProperty'] ?? null,
			'preserveHierarchy' => $cfg['preserveHierarchy'] ?? true,
		];
	}

	/**
	 * @return array{
	 *     enabled: bool,
	 *     targetSlug: string,
	 *     label: string,
	 *     hierarchical: bool,
	 *     objectTypes: list<string>
	 * }
	 */
	public function taxonomyFor(string $sourceTax): array
	{
		$cfg = $this->taxonomyMappings[$sourceTax] ?? null;
		if (null === $cfg) {
			return [
				'enabled' => true,
				'targetSlug' => self::slugify($sourceTax),
				'label' => ucfirst(str_replace(['_', '-'], ' ', $sourceTax)),
				'hierarchical' => 'category' === strtolower($sourceTax) || 'categories' === strtolower($sourceTax),
				'objectTypes' => [],
			];
		}

		return [
			'enabled' => $cfg['enabled'] ?? true,
			'targetSlug' => $cfg['targetSlug'] ?? self::slugify($sourceTax),
			'label' => $cfg['label'] ?? ucfirst($sourceTax),
			'hierarchical' => $cfg['hierarchical'] ?? false,
			'objectTypes' => $cfg['objectTypes'] ?? [],
		];
	}

	private static function slugify(string $raw): string
	{
		$slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', trim($raw)));
		$slug = trim($slug, '-');

		return '' !== $slug ? mb_substr($slug, 0, 64) : 'taxonomy';
	}
}
