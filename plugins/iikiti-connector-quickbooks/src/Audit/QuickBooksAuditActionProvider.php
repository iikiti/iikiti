<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorQuickBooks\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class QuickBooksAuditActionProvider implements AuditActionProviderInterface
{
	public const INVOICE_SYNCED = 'qbo_invoice_synced';
	public const RECONCILED = 'qbo_reconciled';

	#[\Override]
	public function getAuditActions(): array
	{
		return [self::INVOICE_SYNCED, self::RECONCILED];
	}
}
