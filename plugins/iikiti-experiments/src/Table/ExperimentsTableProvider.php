<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class ExperimentsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'experiments',
				owner: 'iikiti-experiments',
				label: 'Experiments',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('slug', 'string', 'Slug'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('kind', 'string', 'Kind'),
					new TableColumnDefinition('scope', 'string', 'Scope'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('target_object_id', 'bigint', 'Target Object ID'),
					new TableColumnDefinition('traffic_allocation_bps', 'integer', 'Traffic Allocation (bps)'),
					new TableColumnDefinition('bucketing_salt', 'string', 'Bucketing Salt', sensitive: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'experiment_variants',
				owner: 'iikiti-experiments',
				label: 'Experiment Variants',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('experiment_id', 'bigint', 'Experiment ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('variant_key', 'string', 'Variant Key'),
					new TableColumnDefinition('label', 'string', 'Label'),
					new TableColumnDefinition('is_control', 'boolean', 'Control'),
					new TableColumnDefinition('weight_bps', 'integer', 'Weight (bps)'),
					new TableColumnDefinition('priority', 'integer', 'Priority'),
				],
			),
			new TableDefinition(
				name: 'experiment_goals',
				owner: 'iikiti-experiments',
				label: 'Experiment Goals',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('experiment_id', 'bigint', 'Experiment ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('goal_key', 'string', 'Goal Key'),
					new TableColumnDefinition('label', 'string', 'Label'),
					new TableColumnDefinition('goal_type', 'string', 'Goal Type'),
					new TableColumnDefinition('is_primary', 'boolean', 'Primary'),
				],
			),
			new TableDefinition(
				name: 'experiment_daily_rollups',
				owner: 'iikiti-experiments',
				label: 'Experiment Daily Rollups',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('experiment_id', 'bigint', 'Experiment ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('bucket_date', 'date', 'Bucket Date'),
					new TableColumnDefinition('consent_state', 'string', 'Consent State'),
					new TableColumnDefinition('exposures', 'bigint', 'Exposures'),
					new TableColumnDefinition('conversions', 'bigint', 'Conversions'),
				],
			),
			new TableDefinition(
				name: 'experiment_event_dedup',
				owner: 'iikiti-experiments',
				label: 'Experiment Event Deduplication',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('dedup_key', 'string', 'Dedup Key', sensitive: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
				],
			),
		];
	}
}
