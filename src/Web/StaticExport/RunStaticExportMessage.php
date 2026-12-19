<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\StaticExport;

final readonly class RunStaticExportMessage
{
	public function __construct(
		public int $buildId,
		public int $siteId,
		public int $targetId,
	) {
	}
}
