<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;

final class EcommerceCheckoutTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_orders',
				owner: EcommerceCheckoutBundle::PLUGIN_SLUG,
				label: 'E-Commerce Orders',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('order_number', 'string', 'Order Number'),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('total_minor', 'bigint', 'Total Minor'),
					new TableColumnDefinition('customer_email', 'string', 'Customer Email', sensitive: true),
					new TableColumnDefinition('guest_access_token_hash', 'string', 'Guest Token Hash', sensitive: true),
					new TableColumnDefinition('fulfillment_mode', 'string', 'Fulfillment Mode'),
					new TableColumnDefinition('sales_channel', 'string', 'Sales Channel'),
					new TableColumnDefinition('shipping_method_code', 'string', 'Shipping Method Code'),
					new TableColumnDefinition('shipping_address_json', 'json', 'Shipping Address', sensitive: true),
					new TableColumnDefinition('pickup_location_id', 'bigint', 'Pickup Location ID'),
					new TableColumnDefinition('pickup_window_start', 'datetime', 'Pickup Window Start'),
					new TableColumnDefinition('pickup_window_end', 'datetime', 'Pickup Window End'),
					new TableColumnDefinition('customer_vat_id', 'string', 'Customer VAT ID', sensitive: true),
					new TableColumnDefinition('vat_reverse_charge', 'boolean', 'VAT Reverse Charge'),
					new TableColumnDefinition('tax_calculation_ref', 'string', 'Tax Calculation Ref'),
					new TableColumnDefinition('tax_provider_code', 'string', 'Tax Provider Code'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_return_requests',
				owner: EcommerceCheckoutBundle::PLUGIN_SLUG,
				label: 'E-Commerce Return Requests (RMAs)',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('reason', 'text', 'Reason', sensitive: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_carts',
				owner: EcommerceCheckoutBundle::PLUGIN_SLUG,
				label: 'E-Commerce Carts',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('guest_token_hash', 'string', 'Guest Token Hash', sensitive: true),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('applied_coupon_code', 'string', 'Applied Coupon Code'),
					new TableColumnDefinition('customer_email', 'string', 'Customer Email', sensitive: true),
					new TableColumnDefinition('fulfillment_mode', 'string', 'Fulfillment Mode'),
					new TableColumnDefinition('shipping_method_code', 'string', 'Shipping Method Code'),
					new TableColumnDefinition('pickup_location_id', 'bigint', 'Pickup Location ID'),
					new TableColumnDefinition('pickup_window_start', 'datetime', 'Pickup Window Start'),
					new TableColumnDefinition('pickup_window_end', 'datetime', 'Pickup Window End'),
					new TableColumnDefinition('customer_vat_id', 'string', 'Customer VAT ID', sensitive: true),
					new TableColumnDefinition('vat_reverse_charge', 'boolean', 'VAT Reverse Charge'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_cart_items',
				owner: EcommerceCheckoutBundle::PLUGIN_SLUG,
				label: 'E-Commerce Cart Items',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('cart_id', 'bigint', 'Cart ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('quantity', 'integer', 'Quantity'),
					new TableColumnDefinition('unit_price_minor', 'bigint', 'Unit Price Minor'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_customer_addresses',
				owner: EcommerceCheckoutBundle::PLUGIN_SLUG,
				label: 'E-Commerce Customer Addresses',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('label', 'string', 'Label'),
					new TableColumnDefinition('recipient_name', 'string', 'Recipient Name', sensitive: true),
					new TableColumnDefinition('company', 'string', 'Company', sensitive: true),
					new TableColumnDefinition('line1', 'string', 'Address Line 1', sensitive: true),
					new TableColumnDefinition('line2', 'string', 'Address Line 2', sensitive: true),
					new TableColumnDefinition('city', 'string', 'City'),
					new TableColumnDefinition('region', 'string', 'Region'),
					new TableColumnDefinition('postal_code', 'string', 'Postal Code', sensitive: true),
					new TableColumnDefinition('country_code', 'string', 'Country Code'),
					new TableColumnDefinition('phone', 'string', 'Phone', sensitive: true),
					new TableColumnDefinition('is_default_shipping', 'boolean', 'Default Shipping'),
					new TableColumnDefinition('is_default_billing', 'boolean', 'Default Billing'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_order_items',
				owner: EcommerceCheckoutBundle::PLUGIN_SLUG,
				label: 'E-Commerce Order Items',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('sku', 'string', 'SKU'),
					new TableColumnDefinition('title', 'string', 'Title'),
					new TableColumnDefinition('quantity', 'integer', 'Quantity'),
					new TableColumnDefinition('unit_price_minor', 'bigint', 'Unit Price Minor'),
					new TableColumnDefinition('total_minor', 'bigint', 'Total Minor'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_order_adjustments',
				owner: EcommerceCheckoutBundle::PLUGIN_SLUG,
				label: 'E-Commerce Order Adjustments',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('type', 'string', 'Type'),
					new TableColumnDefinition('label', 'string', 'Label'),
					new TableColumnDefinition('amount_minor', 'bigint', 'Amount Minor'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_refunds',
				owner: EcommerceCheckoutBundle::PLUGIN_SLUG,
				label: 'E-Commerce Refunds',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('payment_transaction_id', 'bigint', 'Payment Transaction ID'),
					new TableColumnDefinition('idempotency_key', 'string', 'Idempotency Key'),
					new TableColumnDefinition('amount_minor', 'bigint', 'Amount Minor'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('reason', 'text', 'Reason', sensitive: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_digital_entitlements',
				owner: EcommerceCheckoutBundle::PLUGIN_SLUG,
				label: 'E-Commerce Digital Entitlements',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('asset_id', 'bigint', 'Asset ID'),
					new TableColumnDefinition('download_count', 'integer', 'Download Count'),
					new TableColumnDefinition('max_downloads', 'integer', 'Max Downloads'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
				],
			),
		];
	}
}
