<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;

final class EcommerceSubscriptionsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_subscription_plans',
				owner: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Subscription Plans',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('interval_unit', 'string', 'Interval Unit'),
					new TableColumnDefinition('interval_count', 'integer', 'Interval Count'),
					new TableColumnDefinition('trial_days', 'integer', 'Trial Days'),
					new TableColumnDefinition('billing_mode', 'string', 'Billing Mode'),
					new TableColumnDefinition('usage_aggregation', 'string', 'Usage Aggregation'),
					new TableColumnDefinition('grant_user_group_id', 'bigint', 'Grant User Group ID'),
					new TableColumnDefinition('price_minor', 'bigint', 'Price Minor'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_subscriptions',
				owner: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Subscriptions',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('plan_id', 'bigint', 'Plan ID'),
					new TableColumnDefinition('gateway_code', 'string', 'Gateway Code'),
					new TableColumnDefinition('external_subscription_id', 'string', 'External Subscription ID', sensitive: true),
					new TableColumnDefinition('payment_method_token_ref', 'string', 'Payment Method Token Ref', sensitive: true),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('current_period_start', 'datetime', 'Current Period Start'),
					new TableColumnDefinition('current_period_end', 'datetime', 'Current Period End'),
					new TableColumnDefinition('cancel_at_period_end', 'boolean', 'Cancel At Period End'),
					new TableColumnDefinition('dunning_attempt_count', 'integer', 'Dunning Attempt Count'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_subscription_cycles',
				owner: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Subscription Invoice Cycles',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('subscription_id', 'bigint', 'Subscription ID'),
					new TableColumnDefinition('period_start', 'datetime', 'Period Start'),
					new TableColumnDefinition('period_end', 'datetime', 'Period End'),
					new TableColumnDefinition('idempotency_key', 'string', 'Idempotency Key'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('status', 'string', 'Status'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_subscription_usage_records',
				owner: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Subscription Usage Records',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('subscription_id', 'bigint', 'Subscription ID'),
					new TableColumnDefinition('idempotency_key', 'string', 'Idempotency Key'),
					new TableColumnDefinition('quantity', 'bigint', 'Quantity'),
					new TableColumnDefinition('recorded_at', 'datetime', 'Recorded At'),
				],
			),
		];
	}
}
