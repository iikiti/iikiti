<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorXero\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class XeroAuditActionProvider implements AuditActionProviderInterface
{
	public const INVOICE_SYNCED = 'xero_invoice_synced';
	public const RECONCILED = 'xero_reconciled';

	#[\Override]
	public function getAuditActions(): array
	{
		return [self::INVOICE_SYNCED, self::RECONCILED];
	}
}
