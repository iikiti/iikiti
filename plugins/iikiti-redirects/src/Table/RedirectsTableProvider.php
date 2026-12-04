<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Table;

use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableForeignKey;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\Redirects\Entity\RedirectNotFoundLog;
use iikiti\Extension\Redirects\Entity\RedirectRule;

final class RedirectsTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'redirect_rules',
				owner: 'iikiti-redirects',
				label: 'Redirect Rules',
				entityClass: RedirectRule::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('action_type', 'string', 'Action Type', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('match_type', 'string', 'Match Type', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('source_pattern', 'string', 'Source Pattern', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('target_url', 'string', 'Target URL', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('target_route', 'string', 'Target Route', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('controller_params', 'json', 'Controller Params', selectable: true),
					new TableColumnDefinition('status_code', 'integer', 'Status Code', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('preserve_query_string', 'boolean', 'Preserve Query String', filterable: true, selectable: true),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled', filterable: true, selectable: true),
					new TableColumnDefinition('priority', 'integer', 'Priority', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('auto_generated', 'boolean', 'Auto Generated', filterable: true, selectable: true),
					new TableColumnDefinition('source_page_id', 'bigint', 'Source Page ID', filterable: true, selectable: true),
					new TableColumnDefinition('notes', 'string', 'Notes', selectable: true),
					new TableColumnDefinition('hit_count', 'bigint', 'Hit Count', sortable: true, selectable: true, exportable: false),
					new TableColumnDefinition('last_hit_at', 'datetime', 'Last Hit At', sortable: true, selectable: true, exportable: false),
					new TableColumnDefinition('created_by', 'bigint', 'Created By', selectable: true, exportable: false),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At', sortable: true, selectable: true),
				],
				foreignKeys: [
					new TableForeignKey(column: 'source_page_id', targetType: Page::class, nullable: true),
				],
			),
			new TableDefinition(
				name: 'redirect_not_found_logs',
				owner: 'iikiti-redirects',
				label: '404 Monitor Logs',
				entityClass: RedirectNotFoundLog::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
			),
		];
	}
}
