<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsPartial\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class FormsPartialTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(name: 'form_partial_configs', owner: 'iikiti-forms-partial', label: 'Form Partial Configs', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'form_partial_submissions', owner: 'iikiti-forms-partial', label: 'Form Partial Submissions', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
		];
	}
}
