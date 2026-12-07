<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceShipping\EcommerceShippingBundle;

final class EcommerceShippingTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_shipping_zones',
				owner: EcommerceShippingBundle::PLUGIN_SLUG,
				label: 'E-Commerce Shipping Zones',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('code', 'string', 'Code'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('countries_json', 'json', 'Countries'),
					new TableColumnDefinition('states_json', 'json', 'States'),
					new TableColumnDefinition('postal_prefixes_json', 'json', 'Postal Prefixes'),
					new TableColumnDefinition('is_fallback', 'boolean', 'Is Fallback'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_shipping_methods',
				owner: EcommerceShippingBundle::PLUGIN_SLUG,
				label: 'E-Commerce Shipping Methods',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('zone_id', 'bigint', 'Zone ID'),
					new TableColumnDefinition('code', 'string', 'Code'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('calculator_type', 'string', 'Calculator Type'),
					new TableColumnDefinition('config_json', 'json', 'Config'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_shipments',
				owner: EcommerceShippingBundle::PLUGIN_SLUG,
				label: 'E-Commerce Shipments',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('warehouse_id', 'bigint', 'Warehouse ID'),
					new TableColumnDefinition('carrier_code', 'string', 'Carrier Code'),
					new TableColumnDefinition('tracking_number', 'string', 'Tracking Number', sensitive: true),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
		];
	}
}
