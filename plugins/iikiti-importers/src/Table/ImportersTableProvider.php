<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\Importers\Entity\ImportRun;
use iikiti\Extension\Importers\ImportersBundle;

final class ImportersTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'import_runs',
				owner: ImportersBundle::PLUGIN_SLUG,
				label: 'Import Runs',
				entityClass: ImportRun::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('driver', 'string', 'Driver', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('input_mode', 'string', 'Input Mode', filterable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('source_label', 'string', 'Source Label', selectable: true),
					new TableColumnDefinition('staging_dir', 'string', 'Staging Directory', exportable: false),
					new TableColumnDefinition('batch_job_id', 'bigint', 'Batch Job ID', filterable: true, selectable: true),
					new TableColumnDefinition('created_by_user_id', 'bigint', 'Created By', selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At', sortable: true, selectable: true),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'import_run_credentials',
				owner: ImportersBundle::PLUGIN_SLUG,
				label: 'Import Run Credentials',
				primaryKeyColumns: ['run_id'],
				autoIncrementPrimaryKey: false,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('run_id', 'bigint', 'Import Run ID', exportable: false),
					new TableColumnDefinition('encrypted_payload', 'text', 'Encrypted Credentials', exportable: false, sensitive: true),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At', exportable: false),
				],
			),
		];
	}
}
