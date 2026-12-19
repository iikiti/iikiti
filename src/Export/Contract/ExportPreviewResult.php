<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Contract;

final readonly class ExportPreviewResult
{
	/**
	 * @param list<array{key: string, label: string}> $columns
	 * @param list<list<string|int|float|bool|null>>  $sampleRows
	 */
	public function __construct(
		public int $totalMatching,
		public int $maxRows,
		public bool $truncated,
		public array $columns,
		public array $sampleRows,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'totalMatching' => $this->totalMatching,
			'maxRows' => $this->maxRows,
			'truncated' => $this->truncated,
			'columns' => $this->columns,
			'sampleRows' => $this->sampleRows,
		];
	}
}
