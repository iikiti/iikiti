<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableForeignKey;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;

final class EcommerceBundlesTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_bundles',
				owner: EcommerceBundlesBundle::PLUGIN_SLUG,
				label: 'E-Commerce Product Bundles',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('product_id', 'bigint', 'Product ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('bundle_type', 'string', 'Bundle Type'),
					new TableColumnDefinition('pricing_mode', 'string', 'Pricing Mode'),
					new TableColumnDefinition('discount_bps', 'integer', 'Discount (bps)'),
					new TableColumnDefinition('discount_minor', 'bigint', 'Discount Minor'),
					new TableColumnDefinition('min_total_items', 'integer', 'Min Total Items'),
					new TableColumnDefinition('max_total_items', 'integer', 'Max Total Items'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
				foreignKeys: [
					new TableForeignKey('product_id', 'object:product', nullable: false),
					new TableForeignKey('variant_id', 'table:ecommerce_product_variants', nullable: false),
				],
			),
			new TableDefinition(
				name: 'ecommerce_bundle_slots',
				owner: EcommerceBundlesBundle::PLUGIN_SLUG,
				label: 'E-Commerce Bundle Slots',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('bundle_id', 'bigint', 'Bundle ID'),
					new TableColumnDefinition('title', 'string', 'Title'),
					new TableColumnDefinition('position', 'integer', 'Position'),
					new TableColumnDefinition('min_select', 'integer', 'Min Select'),
					new TableColumnDefinition('max_select', 'integer', 'Max Select'),
					new TableColumnDefinition('required', 'boolean', 'Required'),
				],
				foreignKeys: [
					new TableForeignKey('bundle_id', 'table:ecommerce_bundles', nullable: false),
				],
			),
			new TableDefinition(
				name: 'ecommerce_bundle_components',
				owner: EcommerceBundlesBundle::PLUGIN_SLUG,
				label: 'E-Commerce Bundle Components',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('bundle_id', 'bigint', 'Bundle ID'),
					new TableColumnDefinition('slot_id', 'bigint', 'Slot ID'),
					new TableColumnDefinition('component_variant_id', 'bigint', 'Component Variant ID'),
					new TableColumnDefinition('quantity', 'integer', 'Quantity'),
					new TableColumnDefinition('default_selected', 'boolean', 'Default Selected'),
					new TableColumnDefinition('price_override_minor', 'bigint', 'Price Override Minor'),
					new TableColumnDefinition('position', 'integer', 'Position'),
				],
				foreignKeys: [
					new TableForeignKey('bundle_id', 'table:ecommerce_bundles', nullable: false),
					new TableForeignKey('slot_id', 'table:ecommerce_bundle_slots', nullable: true),
					new TableForeignKey('component_variant_id', 'table:ecommerce_product_variants', nullable: false),
				],
			),
			new TableDefinition(
				name: 'ecommerce_cart_bundle_selections',
				owner: EcommerceBundlesBundle::PLUGIN_SLUG,
				label: 'E-Commerce Cart Bundle Selections',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('cart_id', 'bigint', 'Cart ID'),
					new TableColumnDefinition('cart_item_id', 'bigint', 'Cart Item ID'),
					new TableColumnDefinition('bundle_id', 'bigint', 'Bundle ID'),
					new TableColumnDefinition('bundle_variant_id', 'bigint', 'Bundle Variant ID'),
					new TableColumnDefinition('quantity', 'integer', 'Quantity'),
					new TableColumnDefinition('selected_components_json', 'json', 'Selected Components'),
					new TableColumnDefinition('unit_discount_minor', 'bigint', 'Unit Discount Minor'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_order_bundle_snapshots',
				owner: EcommerceBundlesBundle::PLUGIN_SLUG,
				label: 'E-Commerce Order Bundle Snapshots',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('order_item_id', 'bigint', 'Order Item ID'),
					new TableColumnDefinition('bundle_id', 'bigint', 'Bundle ID'),
					new TableColumnDefinition('bundle_variant_id', 'bigint', 'Bundle Variant ID'),
					new TableColumnDefinition('bundle_quantity', 'integer', 'Bundle Quantity'),
					new TableColumnDefinition('components_json', 'json', 'Components Snapshot'),
					new TableColumnDefinition('inventory_state', 'string', 'Inventory State'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_merchandising_rules',
				owner: EcommerceBundlesBundle::PLUGIN_SLUG,
				label: 'E-Commerce Merchandising Rules',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('placement', 'string', 'Placement'),
					new TableColumnDefinition('offer_type', 'string', 'Offer Type'),
					new TableColumnDefinition('priority', 'integer', 'Priority'),
					new TableColumnDefinition('conditions_json', 'json', 'Conditions'),
					new TableColumnDefinition('target_variant_ids_json', 'json', 'Target Variant IDs'),
					new TableColumnDefinition('discount_bps', 'integer', 'Discount (bps)'),
					new TableColumnDefinition('max_recommendations', 'integer', 'Max Recommendations'),
					new TableColumnDefinition('headline', 'string', 'Headline'),
					new TableColumnDefinition('cta_label', 'string', 'CTA Label'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('starts_at', 'datetime', 'Starts At'),
					new TableColumnDefinition('ends_at', 'datetime', 'Ends At'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_upsell_offers',
				owner: EcommerceBundlesBundle::PLUGIN_SLUG,
				label: 'E-Commerce Upsell Offer Tokens',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('rule_id', 'bigint', 'Rule ID'),
					new TableColumnDefinition('placement', 'string', 'Placement'),
					new TableColumnDefinition('source_order_id', 'bigint', 'Source Order ID'),
					new TableColumnDefinition('cart_id', 'bigint', 'Cart ID'),
					new TableColumnDefinition('target_variant_id', 'bigint', 'Target Variant ID'),
					new TableColumnDefinition('discount_bps', 'integer', 'Discount (bps)'),
					new TableColumnDefinition('token_hash', 'string', 'Token Hash', sensitive: true),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
					new TableColumnDefinition('accepted_at', 'datetime', 'Accepted At'),
					new TableColumnDefinition('created_order_id', 'bigint', 'Created Order ID'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_copurchase_pairs',
				owner: EcommerceBundlesBundle::PLUGIN_SLUG,
				label: 'E-Commerce Co-Purchase Pairs',
				primaryKeyColumns: ['site_id', 'product_id', 'related_product_id'],
				autoIncrementPrimaryKey: false,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
			),
		];
	}
}
