<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

final readonly class FieldChange
{
	public const SEVERITY_SAFE = 'safe';
	public const SEVERITY_DATA_AFFECTING = 'data_affecting';
	public const SEVERITY_BREAKING = 'breaking';

	/**
	 * @param array<string, mixed> $details
	 */
	public function __construct(
		public string $field,
		public string $kind,
		public string $severity,
		public string $summary,
		public array $details = [],
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'field' => $this->field,
			'kind' => $this->kind,
			'severity' => $this->severity,
			'summary' => $this->summary,
			'details' => $this->details,
		];
	}
}
