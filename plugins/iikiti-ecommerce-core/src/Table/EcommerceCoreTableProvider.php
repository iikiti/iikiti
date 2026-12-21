<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceCore\EcommerceCoreBundle;

final class EcommerceCoreTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_store_settings',
				owner: EcommerceCoreBundle::PLUGIN_SLUG,
				label: 'E-Commerce Store Settings',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('base_currency', 'string', 'Base Currency'),
					new TableColumnDefinition('tax_inclusive', 'boolean', 'Tax Inclusive'),
					new TableColumnDefinition('reservation_policy', 'string', 'Reservation Policy'),
					new TableColumnDefinition('reservation_ttl_seconds', 'integer', 'Reservation TTL'),
					new TableColumnDefinition('guest_cart_ttl_days', 'integer', 'Guest Cart TTL Days'),
					new TableColumnDefinition('order_number_prefix', 'string', 'Order Prefix'),
					new TableColumnDefinition('invoice_number_prefix', 'string', 'Invoice Prefix'),
					new TableColumnDefinition('next_order_sequence', 'bigint', 'Next Order Sequence'),
					new TableColumnDefinition('next_invoice_sequence', 'bigint', 'Next Invoice Sequence'),
					new TableColumnDefinition('order_modification_window_minutes', 'integer', 'Order Modification Window (min)'),
					new TableColumnDefinition('allow_order_address_change', 'boolean', 'Allow Order Address Change'),
					new TableColumnDefinition('allow_order_payment_change', 'boolean', 'Allow Order Payment Change'),
					new TableColumnDefinition('allow_order_self_cancel', 'boolean', 'Allow Order Self-Cancel'),
					new TableColumnDefinition('allow_digital_order_self_cancel', 'boolean', 'Allow Digital Order Self-Cancel'),
					new TableColumnDefinition('price_list_resolution_strategy', 'string', 'Price List Resolution Strategy'),
					new TableColumnDefinition('allow_coupon_stack_with_price_lists', 'boolean', 'Allow Coupon Stack With Price Lists'),
					new TableColumnDefinition('hide_prices_from_guests', 'boolean', 'Hide Prices From Guests'),
					new TableColumnDefinition('hide_add_to_cart_from_guests', 'boolean', 'Hide Add To Cart From Guests'),
					new TableColumnDefinition('guest_price_label', 'string', 'Guest Price Label'),
					new TableColumnDefinition('store_timezone', 'string', 'Store Timezone'),
					new TableColumnDefinition('closed_behavior', 'string', 'Closed Behavior'),
					new TableColumnDefinition('closed_message', 'text', 'Closed Message'),
					new TableColumnDefinition('store_hours_json', 'json', 'Store Hours JSON'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_currencies',
				owner: EcommerceCoreBundle::PLUGIN_SLUG,
				label: 'E-Commerce Currencies',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('code', 'string', 'ISO-4217 Code'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('is_default', 'boolean', 'Is Default'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_exchange_rates',
				owner: EcommerceCoreBundle::PLUGIN_SLUG,
				label: 'E-Commerce Exchange Rates',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('base_currency', 'string', 'Base Currency'),
					new TableColumnDefinition('target_currency', 'string', 'Target Currency'),
					new TableColumnDefinition('rate', 'decimal', 'Rate'),
					new TableColumnDefinition('source', 'string', 'Source'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
		];
	}
}
