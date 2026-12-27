<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\Directory\DirectoryBundle;

final readonly class DirectoryTableProvider implements TableProviderInterface
{
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'directory_definitions',
				owner: DirectoryBundle::PLUGIN_SLUG,
				label: 'Directory Definitions',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', selectable: true, filterable: true, sortable: true),
					new TableColumnDefinition('site_id', 'bigint', selectable: true, filterable: true),
					new TableColumnDefinition('slug', 'string', selectable: true, filterable: true, sortable: true),
					new TableColumnDefinition('title', 'string', selectable: true, sortable: true),
					new TableColumnDefinition('content_type_slug', 'string', selectable: true, filterable: true),
					new TableColumnDefinition('enabled', 'boolean', selectable: true, filterable: true),
				],
			),
			new TableDefinition(
				name: 'directory_submission_profiles',
				owner: DirectoryBundle::PLUGIN_SLUG,
				label: 'Directory Submission Profiles',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', selectable: true, filterable: true, sortable: true),
					new TableColumnDefinition('site_id', 'bigint', selectable: true, filterable: true),
					new TableColumnDefinition('slug', 'string', selectable: true, filterable: true, sortable: true),
					new TableColumnDefinition('title', 'string', selectable: true, sortable: true),
					new TableColumnDefinition('form_id', 'bigint', selectable: true, filterable: true),
					new TableColumnDefinition('content_type_slug', 'string', selectable: true, filterable: true),
					new TableColumnDefinition('edit_policy', 'string', selectable: true, filterable: true),
					new TableColumnDefinition('enabled', 'boolean', selectable: true, filterable: true),
				],
			),
			new TableDefinition(
				name: 'directory_submission_links',
				owner: DirectoryBundle::PLUGIN_SLUG,
				label: 'Directory Submission Links',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', selectable: true, filterable: true, sortable: true),
					new TableColumnDefinition('site_id', 'bigint', selectable: true, filterable: true),
					new TableColumnDefinition('profile_id', 'bigint', selectable: true, filterable: true),
					new TableColumnDefinition('entry_id', 'bigint', selectable: true, filterable: true),
					new TableColumnDefinition('submitter_email_hash', 'string', sensitive: true),
					new TableColumnDefinition('submitter_email_key_id', 'string', sensitive: true),
					new TableColumnDefinition('submitter_email_encrypted', 'text', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'directory_owner_edit_tokens',
				owner: DirectoryBundle::PLUGIN_SLUG,
				label: 'Directory Owner-Edit Tokens',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', selectable: true, filterable: true, sortable: true),
					new TableColumnDefinition('token_id', 'string', sensitive: true),
					new TableColumnDefinition('site_id', 'bigint', selectable: true, filterable: true),
					new TableColumnDefinition('entry_id', 'bigint', selectable: true, filterable: true),
					new TableColumnDefinition('state_salt', 'string', sensitive: true),
					new TableColumnDefinition('expires_at', 'datetime', selectable: true, sortable: true),
					new TableColumnDefinition('revoked_at', 'datetime', selectable: true),
					new TableColumnDefinition('use_count', 'integer', selectable: true),
				],
			),
			new TableDefinition(
				name: 'directory_entry_index',
				owner: DirectoryBundle::PLUGIN_SLUG,
				label: 'Directory Entry Index',
				primaryKeyColumns: ['entry_id'],
				autoIncrementPrimaryKey: false,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('entry_id', 'bigint', selectable: true, filterable: true, sortable: true),
					new TableColumnDefinition('site_id', 'bigint', selectable: true, filterable: true),
					new TableColumnDefinition('content_type_slug', 'string', selectable: true, filterable: true),
					new TableColumnDefinition('title', 'string', selectable: true, sortable: true),
					new TableColumnDefinition('slug', 'string', selectable: true),
					new TableColumnDefinition('is_published', 'boolean', selectable: true, filterable: true),
					new TableColumnDefinition('latitude', 'float', selectable: true),
					new TableColumnDefinition('longitude', 'float', selectable: true),
				],
			),
		];
	}
}
