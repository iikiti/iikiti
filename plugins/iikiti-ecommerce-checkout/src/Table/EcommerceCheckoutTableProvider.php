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
		];
	}
}
