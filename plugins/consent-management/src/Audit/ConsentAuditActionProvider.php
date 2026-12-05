<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class ConsentAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'consent_granted',
			'consent_updated',
			'consent_withdrawn',
			'consent_merged',
			'consent_config_updated',
			'consent_group_updated',
			'consent_receipt_exported',
			'consent_leak_scan_completed',
			'consent_retention_pruned',
		];
	}
}
