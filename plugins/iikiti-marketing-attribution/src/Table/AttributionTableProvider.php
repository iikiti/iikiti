<?php

declare(strict_types=1);

namespace iikiti\Extension\MarketingAttribution\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class AttributionTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'attribution_site_configs',
				owner: 'iikiti-marketing-attribution',
				label: 'Attribution Site Configs',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('ttl_days', 'integer', 'TTL Days'),
					new TableColumnDefinition('attribution_model', 'string', 'Model'),
					new TableColumnDefinition('consent_category', 'string', 'Consent Category'),
					new TableColumnDefinition('require_consent', 'boolean', 'Require Consent'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'attribution_parameters',
				owner: 'iikiti-marketing-attribution',
				label: 'Attribution Parameters',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('param_key', 'string', 'Parameter Key'),
					new TableColumnDefinition('label', 'string', 'Label'),
					new TableColumnDefinition('category', 'string', 'Category'),
					new TableColumnDefinition('is_builtin', 'boolean', 'Built-In'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
		];
	}
}
