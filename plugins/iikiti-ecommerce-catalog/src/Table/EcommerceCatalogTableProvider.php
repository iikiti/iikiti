<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceCatalog\EcommerceCatalogBundle;

final class EcommerceCatalogTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_product_slug_registry',
				owner: EcommerceCatalogBundle::PLUGIN_SLUG,
				label: 'E-Commerce Product Slugs',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('slug', 'string', 'Slug'),
					new TableColumnDefinition('product_id', 'bigint', 'Product ID'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_product_variants',
				owner: EcommerceCatalogBundle::PLUGIN_SLUG,
				label: 'E-Commerce Product Variants',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('product_id', 'bigint', 'Product ID'),
					new TableColumnDefinition('sku', 'string', 'SKU'),
					new TableColumnDefinition('title', 'string', 'Title'),
					new TableColumnDefinition('is_default', 'boolean', 'Is Default'),
					new TableColumnDefinition('price_minor', 'bigint', 'Price Minor'),
					new TableColumnDefinition('compare_at_price_minor', 'bigint', 'Compare At Price Minor'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('weight_grams', 'integer', 'Weight Grams'),
					new TableColumnDefinition('track_inventory', 'boolean', 'Track Inventory'),
					new TableColumnDefinition('allow_backorder', 'boolean', 'Allow Backorder'),
					new TableColumnDefinition('tax_class_code', 'string', 'Tax Class'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('position', 'integer', 'Position'),
				],
			),
		];
	}
}
