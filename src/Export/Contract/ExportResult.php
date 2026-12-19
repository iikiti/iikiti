<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Contract;

final readonly class ExportResult
{
	/**
	 * @param list<string>                           $headers
	 * @param list<string>                           $columnKeys
	 * @param list<list<string|int|float|bool|null>> $rows
	 */
	public function __construct(
		public array $headers,
		public array $columnKeys,
		public array $rows,
		public int $rowCount,
		public int $totalMatching,
		public bool $truncated = false,
	) {
	}
}
