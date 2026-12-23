<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\GeoRouting\GeoRoutingBundle;

final class GeoRoutingTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'geo_routing_rules',
				owner: GeoRoutingBundle::PLUGIN_SLUG,
				label: 'Geo-Routing Rules',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('priority', 'integer', 'Priority'),
					new TableColumnDefinition('match_countries', 'json', 'Match Countries'),
					new TableColumnDefinition('match_regions', 'json', 'Match Regions'),
					new TableColumnDefinition('match_continents', 'json', 'Match Continents'),
					new TableColumnDefinition('match_eu', 'boolean', 'Match EU'),
					new TableColumnDefinition('negate_geo', 'boolean', 'Negate Geo'),
					new TableColumnDefinition('path_pattern', 'string', 'Path Pattern'),
					new TableColumnDefinition('path_match_type', 'string', 'Path Match Type'),
					new TableColumnDefinition('action_type', 'string', 'Action Type'),
					new TableColumnDefinition('target_url', 'string', 'Target URL'),
					new TableColumnDefinition('status_code', 'integer', 'Status Code'),
					new TableColumnDefinition('suggested_locale', 'string', 'Suggested Locale'),
					new TableColumnDefinition('suggested_currency', 'string', 'Suggested Currency'),
					new TableColumnDefinition('banner_message', 'string', 'Banner Message'),
					new TableColumnDefinition('preserve_query_string', 'boolean', 'Preserve Query String'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
		];
	}
}
