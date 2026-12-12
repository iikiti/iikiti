<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

final readonly class DataSubjectExportResult
{
	/**
	 * @param array<string, list<array<string, mixed>>> $records
	 * @param list<DataSubjectAttachment>               $attachments
	 * @param list<string>                              $notes
	 */
	public function __construct(
		public string $contributorKey,
		public string $pluginSlug,
		public array $records = [],
		public array $attachments = [],
		public int $recordCount = 0,
		public array $notes = [],
	) {
	}

	/**
	 * @param list<string> $notes
	 */
	public static function empty(string $contributorKey, string $pluginSlug, array $notes = []): self
	{
		return new self($contributorKey, $pluginSlug, [], [], 0, $notes);
	}
}
