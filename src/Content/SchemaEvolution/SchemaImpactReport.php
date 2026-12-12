<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

final readonly class SchemaImpactReport
{
	/**
	 * @param list<FieldChange>                                                                                                       $changes
	 * @param array<int, int>                                                                                                         $entriesBySite
	 * @param array<string, int>                                                                                                      $orphanProperties
	 * @param array<string, array{failed: int, samples: list<array{entryId: int, title: string, siteId: int, reason: string}>}>       $validationFailures
	 * @param list<array<string, mixed>>                                                                                              $queryBlockReferences
	 * @param array<string, int>                                                                                                      $fieldReferenceCounts
	 * @param array<string, array{references: list<array<string, mixed>>, truncated: bool, fieldReferenceCounts: array<string, int>}> $referencesByProvider
	 */
	public function __construct(
		public int $contentTypeId,
		public string $slug,
		public int $currentVersion,
		public int $nextVersion,
		public array $changes,
		public int $totalEntries,
		public array $entriesBySite,
		public array $orphanProperties,
		public array $validationFailures,
		public bool $scanComplete,
		public int $scannedValues,
		public array $queryBlockReferences,
		public bool $referencesTruncated,
		public array $fieldReferenceCounts,
		public bool $requiresConfirmation,
		public int $estimatedAffectedValues,
		public ?string $impactToken = null,
		public array $referencesByProvider = [],
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'contentTypeId' => $this->contentTypeId,
			'slug' => $this->slug,
			'currentVersion' => $this->currentVersion,
			'nextVersion' => $this->nextVersion,
			'changes' => array_map(static fn (FieldChange $c): array => $c->toArray(), $this->changes),
			'totalEntries' => $this->totalEntries,
			'entriesBySite' => $this->entriesBySite,
			'orphanProperties' => $this->orphanProperties,
			'validationFailures' => $this->validationFailures,
			'scanComplete' => $this->scanComplete,
			'scannedValues' => $this->scannedValues,
			'queryBlockReferences' => $this->queryBlockReferences,
			'referencesTruncated' => $this->referencesTruncated,
			'fieldReferenceCounts' => $this->fieldReferenceCounts,
			'referencesByProvider' => $this->referencesByProvider,
			'requiresConfirmation' => $this->requiresConfirmation,
			'estimatedAffectedValues' => $this->estimatedAffectedValues,
			'impactToken' => $this->impactToken,
		];
	}
}
