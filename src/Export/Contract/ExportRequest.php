<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Contract;

use iikiti\CMS\Export\Condition\ConditionGroup;
use iikiti\CMS\Export\TabularExportFormat;

final readonly class ExportRequest
{
	public const string MODE_ALL = 'all';
	public const string MODE_SELECTED = 'selected';
	public const string MODE_FILTERED = 'filtered';

	public const int MAX_SELECTED_IDS = 10000;
	public const int MAX_SCAN_ROWS = 50000;
	public const int PREVIEW_MAX_SCAN_ROWS = 5000;

	/**
	 * @param 'all'|'selected'|'filtered' $mode
	 * @param list<int>                   $selectedIds
	 * @param list<string>                $columns
	 */
	public function __construct(
		public string $datasetKey,
		public int $siteId,
		public TabularExportFormat $format,
		public string $mode = self::MODE_ALL,
		public array $selectedIds = [],
		public ?ConditionGroup $conditions = null,
		public array $columns = [],
		public ?int $limit = null,
	) {
	}
}
