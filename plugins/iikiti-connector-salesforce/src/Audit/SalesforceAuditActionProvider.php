<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSalesforce\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class SalesforceAuditActionProvider implements AuditActionProviderInterface
{
	public const RECORD_SYNCED = 'salesforce_record_synced';
	public const INBOUND_APPLIED = 'salesforce_inbound_applied';

	#[\Override]
	public function getAuditActions(): array
	{
		return [self::RECORD_SYNCED, self::INBOUND_APPLIED];
	}
}
