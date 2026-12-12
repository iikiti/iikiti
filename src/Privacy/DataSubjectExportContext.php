<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

final readonly class DataSubjectExportContext
{
	public function __construct(
		public bool $includeAttachments = true,
		public int $maxRecordsPerCategory = 10_000,
		public int $siteId = 0,
	) {
	}
}
