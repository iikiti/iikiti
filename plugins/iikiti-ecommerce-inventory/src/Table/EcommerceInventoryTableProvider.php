<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableForeignKey;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceInventory\EcommerceInventoryBundle;

final class EcommerceInventoryTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_warehouses',
				owner: EcommerceInventoryBundle::PLUGIN_SLUG,
				label: 'E-Commerce Warehouses',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('code', 'string', 'Code'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('priority', 'integer', 'Priority'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('contact_email', 'string', 'Contact Email', sensitive: true),
					new TableColumnDefinition('contact_phone', 'string', 'Contact Phone', sensitive: true),
					new TableColumnDefinition('business_location_id', 'bigint', 'Business Location ID'),
				],
				foreignKeys: [
					new TableForeignKey('business_location_id', 'object:business_location', nullable: true),
				],
			),
			new TableDefinition(
				name: 'ecommerce_inventory_items',
				owner: EcommerceInventoryBundle::PLUGIN_SLUG,
				label: 'E-Commerce Inventory Items',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('warehouse_id', 'bigint', 'Warehouse ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('on_hand', 'integer', 'On Hand'),
					new TableColumnDefinition('reserved', 'integer', 'Reserved'),
					new TableColumnDefinition('low_stock_threshold', 'integer', 'Low Stock Threshold'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_inventory_ledger',
				owner: EcommerceInventoryBundle::PLUGIN_SLUG,
				label: 'E-Commerce Inventory Ledger',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('warehouse_id', 'bigint', 'Warehouse ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('delta', 'integer', 'Delta'),
					new TableColumnDefinition('reason', 'string', 'Reason'),
					new TableColumnDefinition('reference_type', 'string', 'Reference Type'),
					new TableColumnDefinition('reference_id', 'bigint', 'Reference ID'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_stock_reservations',
				owner: EcommerceInventoryBundle::PLUGIN_SLUG,
				label: 'E-Commerce Stock Reservations',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('warehouse_id', 'bigint', 'Warehouse ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('quantity', 'integer', 'Quantity'),
					new TableColumnDefinition('owner_type', 'string', 'Owner Type'),
					new TableColumnDefinition('owner_id', 'bigint', 'Owner ID'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
		];
	}
}
