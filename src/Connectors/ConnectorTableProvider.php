<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class ConnectorTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'connector_bindings',
				owner: 'iikiti-connectors',
				label: 'Connector Bindings',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('plugin_slug', 'string', 'Plugin Slug'),
					new TableColumnDefinition('connector_key', 'string', 'Connector Key'),
					new TableColumnDefinition('connected_account_id', 'bigint', 'Connected Account ID'),
					new TableColumnDefinition('category', 'string', 'Category'),
					new TableColumnDefinition('direction', 'string', 'Direction'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('config_json', 'json', 'Config'),
					new TableColumnDefinition('field_mapping_json', 'json', 'Field Mapping'),
					new TableColumnDefinition('last_sync_at', 'datetime', 'Last Sync At'),
					new TableColumnDefinition('last_status', 'string', 'Last Status'),
					new TableColumnDefinition('last_error', 'string', 'Last Error'),
				],
			),
			new TableDefinition(
				name: 'connector_entity_links',
				owner: 'iikiti-connectors',
				label: 'Connector Entity Links',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('plugin_slug', 'string', 'Plugin Slug'),
					new TableColumnDefinition('connector_key', 'string', 'Connector Key'),
					new TableColumnDefinition('local_entity_type', 'string', 'Local Entity Type'),
					new TableColumnDefinition('local_entity_id', 'string', 'Local Entity ID'),
					new TableColumnDefinition('external_entity_type', 'string', 'External Entity Type'),
					new TableColumnDefinition('external_entity_id', 'string', 'External Entity ID'),
					new TableColumnDefinition('sync_state', 'string', 'Sync State'),
					new TableColumnDefinition('last_synced_at', 'datetime', 'Last Synced At'),
				],
			),
			new TableDefinition(
				name: 'connector_sync_events',
				owner: 'iikiti-connectors',
				label: 'Connector Sync Events',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('plugin_slug', 'string', 'Plugin Slug'),
					new TableColumnDefinition('connector_key', 'string', 'Connector Key'),
					new TableColumnDefinition('direction', 'string', 'Direction'),
					new TableColumnDefinition('event_key', 'string', 'Event Key'),
					new TableColumnDefinition('idempotency_key', 'string', 'Idempotency Key'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('attempt_count', 'integer', 'Attempt Count'),
					new TableColumnDefinition('http_status', 'integer', 'HTTP Status'),
					new TableColumnDefinition('error_summary', 'string', 'Error Summary'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
		];
	}
}
