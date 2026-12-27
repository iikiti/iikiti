<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class TranslationTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'translation_locale_states',
				owner: 'iikiti-translation',
				label: 'Translation Locale States',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('object_type', 'string', 'Object Type'),
					new TableColumnDefinition('object_id', 'bigint', 'Object ID'),
					new TableColumnDefinition('locale', 'string', 'Locale'),
					new TableColumnDefinition('source_locale', 'string', 'Source Locale'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('coverage_pct', 'integer', 'Coverage %'),
					new TableColumnDefinition('ai_generated', 'boolean', 'AI Generated'),
				],
			),
			new TableDefinition(
				name: 'translation_memory_entries',
				owner: 'iikiti-translation',
				label: 'Translation Memory Entries',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('source_locale', 'string', 'Source Locale'),
					new TableColumnDefinition('target_locale', 'string', 'Target Locale'),
					new TableColumnDefinition('source_text', 'text', 'Source Text'),
					new TableColumnDefinition('target_text', 'text', 'Target Text'),
					new TableColumnDefinition('origin', 'string', 'Origin'),
					new TableColumnDefinition('quality_score', 'integer', 'Quality Score'),
				],
			),
			new TableDefinition(
				name: 'translation_glossary_terms',
				owner: 'iikiti-translation',
				label: 'Translation Glossary Terms',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('source_locale', 'string', 'Source Locale'),
					new TableColumnDefinition('target_locale', 'string', 'Target Locale'),
					new TableColumnDefinition('source_term', 'string', 'Source Term'),
					new TableColumnDefinition('target_term', 'string', 'Target Term'),
					new TableColumnDefinition('do_not_translate', 'boolean', 'Do Not Translate'),
				],
			),
			new TableDefinition(
				name: 'translation_connector_bindings',
				owner: 'iikiti-translation',
				label: 'Translation Connector Bindings',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('connector_key', 'string', 'Connector Key'),
					new TableColumnDefinition('connected_account_id', 'bigint', 'Connected Account ID'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('webhook_secret_ref', 'string', 'Webhook Secret Ref', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'translation_external_syncs',
				owner: 'iikiti-translation',
				label: 'Translation External Syncs',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('connector_key', 'string', 'Connector Key'),
					new TableColumnDefinition('translation_job_id', 'bigint', 'Translation Job ID'),
					new TableColumnDefinition('external_ref', 'string', 'External Reference'),
					new TableColumnDefinition('state', 'string', 'State'),
				],
			),
		];
	}
}
