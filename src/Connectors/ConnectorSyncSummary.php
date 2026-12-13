<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

final readonly class ConnectorSyncSummary
{
	public function __construct(
		public int $processed = 0,
		public int $updated = 0,
		public int $skipped = 0,
		public int $errors = 0,
		public ?string $lastError = null,
	) {
	}
}
