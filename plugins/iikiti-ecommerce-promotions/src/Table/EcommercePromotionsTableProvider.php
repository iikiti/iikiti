<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommercePromotions\EcommercePromotionsBundle;

final class EcommercePromotionsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_promotions',
				owner: EcommercePromotionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Promotions',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('priority', 'integer', 'Priority'),
					new TableColumnDefinition('exclusive', 'boolean', 'Exclusive'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_promotion_redemptions',
				owner: EcommercePromotionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Promotion Redemptions',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('coupon_id', 'bigint', 'Coupon ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('customer_key', 'string', 'Customer Key', sensitive: true),
					new TableColumnDefinition('customer_email_hash', 'string', 'Customer Email Hash', sensitive: true),
					new TableColumnDefinition('enforce_single_use', 'boolean', 'Enforce Single Use'),
					new TableColumnDefinition('redeemed_at', 'datetime', 'Redeemed At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_price_lists',
				owner: EcommercePromotionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Price Lists',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('user_group_id', 'bigint', 'User Group ID'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('priority', 'integer', 'Priority'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('starts_at', 'datetime', 'Starts At'),
					new TableColumnDefinition('ends_at', 'datetime', 'Ends At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_price_list_entries',
				owner: EcommercePromotionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Price List Entries',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('price_list_id', 'bigint', 'Price List ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('scope_type', 'string', 'Scope Type'),
					new TableColumnDefinition('scope_id', 'bigint', 'Scope ID'),
					new TableColumnDefinition('min_quantity', 'integer', 'Min Quantity'),
					new TableColumnDefinition('max_quantity', 'integer', 'Max Quantity'),
					new TableColumnDefinition('min_subtotal_minor', 'bigint', 'Min Subtotal Minor'),
					new TableColumnDefinition('discount_type', 'string', 'Discount Type'),
					new TableColumnDefinition('unit_price_minor', 'bigint', 'Unit Price Minor'),
					new TableColumnDefinition('percentage_bps', 'integer', 'Percentage BPS'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_coupons',
				owner: EcommercePromotionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Coupons',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('promotion_id', 'bigint', 'Promotion ID'),
					new TableColumnDefinition('code_normalized', 'string', 'Code'),
					new TableColumnDefinition('max_uses', 'integer', 'Max Uses'),
					new TableColumnDefinition('max_uses_per_customer', 'integer', 'Max Uses Per Customer'),
					new TableColumnDefinition('used_count', 'integer', 'Used Count'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('starts_at', 'datetime', 'Starts At'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
					new TableColumnDefinition('require_authenticated_identity', 'boolean', 'Require Authenticated Identity'),
					new TableColumnDefinition('restriction_expression_json', 'json', 'Restriction Expression', sensitive: true),
					new TableColumnDefinition('allow_stack_with_price_lists', 'boolean', 'Allow Stack With Price Lists'),
				],
			),
		];
	}
}
