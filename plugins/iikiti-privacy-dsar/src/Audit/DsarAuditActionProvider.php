<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class DsarAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'dsar_request_created',
			'dsar_request_verified',
			'dsar_request_approved',
			'dsar_request_rejected',
			'dsar_request_completed',
			'dsar_request_failed',
			'dsar_export_downloaded',
			'dsar_export_purged',
			'dsar_retention_policy_updated',
			'dsar_retention_pruned',
		];
	}
}
