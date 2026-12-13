<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceWishlists\EcommerceWishlistsBundle;

final class WishlistsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_wishlists',
				owner: EcommerceWishlistsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Wishlists',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('guest_token_hash', 'string', 'Guest Token Hash', sensitive: true),
					new TableColumnDefinition('share_token_hash', 'string', 'Share Token Hash', sensitive: true),
					new TableColumnDefinition('name', 'string', 'Name'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_wishlist_items',
				owner: EcommerceWishlistsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Wishlist Items',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: null,
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('wishlist_id', 'bigint', 'Wishlist ID'),
					new TableColumnDefinition('product_id', 'bigint', 'Product ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_back_in_stock_subscriptions',
				owner: EcommerceWishlistsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Back-in-Stock Subscriptions',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('customer_email', 'string', 'Customer Email', sensitive: true),
					new TableColumnDefinition('email_hash', 'string', 'Email Hash', sensitive: true),
					new TableColumnDefinition('unsubscribe_token_hash', 'string', 'Unsubscribe Token Hash', sensitive: true),
					new TableColumnDefinition('status', 'string', 'Status'),
				],
			),
		];
	}
}
