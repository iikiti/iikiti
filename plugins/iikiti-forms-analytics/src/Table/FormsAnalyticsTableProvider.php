<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsAnalytics\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class FormsAnalyticsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(name: 'form_analytics_rules', owner: 'iikiti-forms-analytics', label: 'Form Analytics Rules', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'form_analytics_assignments', owner: 'iikiti-forms-analytics', label: 'Form Analytics Assignments', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
		];
	}
}
