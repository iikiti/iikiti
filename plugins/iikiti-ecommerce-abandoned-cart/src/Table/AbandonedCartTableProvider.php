<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceAbandonedCart\EcommerceAbandonedCartBundle;

final class AbandonedCartTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_abandoned_cart_sequences',
				owner: EcommerceAbandonedCartBundle::PLUGIN_SLUG,
				label: 'Abandoned Cart Sequences',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('step_number', 'integer', 'Step Number'),
					new TableColumnDefinition('delay_minutes', 'integer', 'Delay Minutes'),
					new TableColumnDefinition('sender_key', 'string', 'Sender Key'),
					new TableColumnDefinition('coupon_promotion_id', 'bigint', 'Coupon Promotion ID'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_abandoned_cart_recoveries',
				owner: EcommerceAbandonedCartBundle::PLUGIN_SLUG,
				label: 'Abandoned Cart Recoveries',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('cart_id', 'bigint', 'Cart ID'),
					new TableColumnDefinition('customer_email', 'string', 'Customer Email', sensitive: true),
					new TableColumnDefinition('email_hash', 'string', 'Email Hash', sensitive: true),
					new TableColumnDefinition('recovery_token_hash', 'string', 'Recovery Token Hash', sensitive: true),
					new TableColumnDefinition('unsubscribe_token_hash', 'string', 'Unsubscribe Token Hash', sensitive: true),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('consent_granted', 'boolean', 'Consent Granted'),
				],
			),
		];
	}
}
