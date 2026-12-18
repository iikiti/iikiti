<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class ImportersAuditActionProvider implements AuditActionProviderInterface
{
	/**
	 * @return list<string>
	 */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'import_run_staged',
			'import_run_previewed',
			'import_run_started',
			'import_run_completed',
			'import_run_cancelled',
			'import_run_pruned',
		];
	}
}
