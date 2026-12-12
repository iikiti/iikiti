<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequest;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequestItem;
use iikiti\Extension\PrivacyDsar\Entity\DsarRetentionPolicy;
use iikiti\Extension\PrivacyDsar\Entity\DsarRetentionRun;
use iikiti\Extension\PrivacyDsar\PrivacyDsarBundle;

final class PrivacyDsarTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'dsar_requests',
				owner: PrivacyDsarBundle::PLUGIN_SLUG,
				label: 'DSAR Requests',
				entityClass: DsarRequest::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('request_uuid', 'string', 'Request UUID', filterable: true, selectable: true),
					new TableColumnDefinition('request_type', 'string', 'Request Type', filterable: true, selectable: true),
					new TableColumnDefinition('intake_channel', 'string', 'Intake Channel', filterable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('subject_user_id', 'bigint', 'Subject User ID', filterable: true, selectable: true),
					new TableColumnDefinition('subject_email_encrypted', 'text', 'Encrypted Subject Email', sensitive: true),
					new TableColumnDefinition('verification_token_hash', 'string', 'Verification Token Hash', sensitive: true),
					new TableColumnDefinition('export_artifact_path', 'string', 'Export Artifact Path', sensitive: true),
					new TableColumnDefinition('export_download_token_hash', 'string', 'Export Download Token Hash', sensitive: true),
					new TableColumnDefinition('due_at', 'datetime', 'Due At', sortable: true, selectable: true),
					new TableColumnDefinition('completed_at', 'datetime', 'Completed At', sortable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'dsar_request_items',
				owner: PrivacyDsarBundle::PLUGIN_SLUG,
				label: 'DSAR Request Contributor Items',
				entityClass: DsarRequestItem::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('request_id', 'bigint', 'Request ID', filterable: true, selectable: true),
					new TableColumnDefinition('contributor_key', 'string', 'Contributor Key', filterable: true, selectable: true),
					new TableColumnDefinition('plugin_slug', 'string', 'Plugin Slug', filterable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, selectable: true),
					new TableColumnDefinition('outcome', 'string', 'Outcome', filterable: true, selectable: true),
					new TableColumnDefinition('record_count', 'integer', 'Record Count', selectable: true),
					new TableColumnDefinition('affected_count', 'integer', 'Affected Count', selectable: true),
					new TableColumnDefinition('retained_count', 'integer', 'Retained Count', selectable: true),
				],
			),
			new TableDefinition(
				name: 'dsar_retention_policies',
				owner: PrivacyDsarBundle::PLUGIN_SLUG,
				label: 'DSAR Retention Policies',
				entityClass: DsarRetentionPolicy::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('contributor_key', 'string', 'Contributor Key', filterable: true, selectable: true),
					new TableColumnDefinition('category_key', 'string', 'Category Key', filterable: true, selectable: true),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled', filterable: true, selectable: true),
					new TableColumnDefinition('retention_days', 'integer', 'Retention Days', sortable: true, selectable: true),
					new TableColumnDefinition('action', 'string', 'Action', filterable: true, selectable: true),
					new TableColumnDefinition('legal_basis', 'string', 'Legal Basis', filterable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'dsar_retention_runs',
				owner: PrivacyDsarBundle::PLUGIN_SLUG,
				label: 'DSAR Retention Runs',
				entityClass: DsarRetentionRun::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('trigger_type', 'string', 'Trigger Type', filterable: true, selectable: true),
					new TableColumnDefinition('dry_run', 'boolean', 'Dry Run', filterable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, selectable: true),
					new TableColumnDefinition('policies_evaluated', 'integer', 'Policies Evaluated', selectable: true),
					new TableColumnDefinition('total_deleted', 'integer', 'Total Deleted', selectable: true),
					new TableColumnDefinition('total_anonymized', 'integer', 'Total Anonymized', selectable: true),
					new TableColumnDefinition('started_at', 'datetime', 'Started At', sortable: true, selectable: true),
				],
			),
		];
	}
}
