<?php

declare(strict_types=1);

namespace iikiti\Extension\CspReporting\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\CspReporting\Entity\CspReport;

final class CspReportingTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'csp_reports',
				owner: 'iikiti-csp-reporting',
				label: 'CSP Reports',
				entityClass: CspReport::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('blocked_origin', 'string', 'Blocked Origin', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('document_path', 'string', 'Document Path', filterable: true, selectable: true),
					new TableColumnDefinition('violated_directive', 'string', 'Violated Directive', filterable: true, selectable: true),
					new TableColumnDefinition('effective_directive', 'string', 'Effective Directive', filterable: true, selectable: true),
					new TableColumnDefinition('report_format', 'string', 'Report Format', filterable: true, selectable: true),
					new TableColumnDefinition('fingerprint', 'string', 'Fingerprint', filterable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
		];
	}
}
