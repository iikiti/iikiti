<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class SyncAuditActionProvider implements AuditActionProviderInterface
{
	public function getAuditActions(): array
	{
		return [
			'sync_pull',
			'sync_push',
			'sync_auto_run',
			'sync_conflict_resolve',
			'sync_policy_change',
			'sync_remote_change',
		];
	}
}
