<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Dto;

final readonly class ImportInspectionResult
{
	/**
	 * @param list<array{sourceType: string, label: string, count: int, fields: list<string>}> $sourceTypes
	 * @param list<array{slug: string, label: string, count: int, hierarchical: bool}>           $taxonomies
	 * @param list<array<string, mixed>>                                                         $samples
	 * @param list<string>                                                                       $warnings
	 * @param array<string, mixed>                                                               $metadata
	 */
	public function __construct(
		public array $sourceTypes,
		public array $taxonomies,
		public int $mediaCount,
		public array $samples = [],
		public array $warnings = [],
		public array $metadata = [],
	) {
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'sourceTypes' => $this->sourceTypes,
			'taxonomies' => $this->taxonomies,
			'mediaCount' => $this->mediaCount,
			'samples' => $this->samples,
			'warnings' => $this->warnings,
			'metadata' => $this->metadata,
		];
	}
}
