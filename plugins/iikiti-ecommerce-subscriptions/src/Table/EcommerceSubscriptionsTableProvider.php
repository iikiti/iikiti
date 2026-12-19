<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableForeignKey;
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
					new TableColumnDefinition('dunning_schedule_id', 'bigint', 'Dunning Schedule ID'),
				],
				foreignKeys: [
					new TableForeignKey('dunning_schedule_id', 'table:ecommerce_subscription_dunning_schedules', nullable: true),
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
					new TableColumnDefinition('external_customer_id', 'string', 'External Customer ID', sensitive: true),
					new TableColumnDefinition('payment_method_token_ref', 'string', 'Payment Method Token Ref', sensitive: true),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('current_period_start', 'datetime', 'Current Period Start'),
					new TableColumnDefinition('current_period_end', 'datetime', 'Current Period End'),
					new TableColumnDefinition('cancel_at_period_end', 'boolean', 'Cancel At Period End'),
					new TableColumnDefinition('dunning_attempt_count', 'integer', 'Dunning Attempt Count'),
					new TableColumnDefinition('dunning_schedule_id', 'bigint', 'Dunning Schedule ID'),
					new TableColumnDefinition('dunning_status', 'string', 'Dunning Status'),
					new TableColumnDefinition('dunning_started_at', 'datetime', 'Dunning Started At'),
					new TableColumnDefinition('next_retry_at', 'datetime', 'Next Retry At'),
					new TableColumnDefinition('grace_period_ends_at', 'datetime', 'Grace Period Ends At'),
					new TableColumnDefinition('last_payment_attempt_at', 'datetime', 'Last Payment Attempt At'),
					new TableColumnDefinition('last_failure_type', 'string', 'Last Failure Type'),
					new TableColumnDefinition('last_failure_code', 'string', 'Last Failure Code'),
					new TableColumnDefinition('last_failure_message', 'string', 'Last Failure Message', sensitive: true),
					new TableColumnDefinition('active_cycle_id', 'bigint', 'Active Cycle ID'),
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
			new TableDefinition(
				name: 'ecommerce_subscription_dunning_schedules',
				owner: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Subscription Dunning Schedules',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('is_default', 'boolean', 'Is Default'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('grace_period_hours', 'integer', 'Grace Period Hours'),
					new TableColumnDefinition('exhaustion_action', 'string', 'Exhaustion Action'),
					new TableColumnDefinition('hard_decline_policy', 'string', 'Hard Decline Policy'),
					new TableColumnDefinition('smart_retry_enabled', 'boolean', 'Smart Retry Enabled'),
					new TableColumnDefinition('quiet_hours_start', 'smallint', 'Quiet Hours Start (UTC)'),
					new TableColumnDefinition('quiet_hours_end', 'smallint', 'Quiet Hours End (UTC)'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_subscription_dunning_steps',
				owner: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Subscription Dunning Steps',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('schedule_id', 'bigint', 'Schedule ID'),
					new TableColumnDefinition('step_number', 'smallint', 'Step Number'),
					new TableColumnDefinition('delay_hours', 'integer', 'Delay Hours'),
					new TableColumnDefinition('email_sender_key', 'string', 'Email Sender Key'),
					new TableColumnDefinition('subject_override', 'string', 'Subject Override'),
					new TableColumnDefinition('send_card_update_link', 'boolean', 'Send Card Update Link'),
				],
				foreignKeys: [
					new TableForeignKey('schedule_id', 'table:ecommerce_subscription_dunning_schedules', nullable: false),
				],
			),
			new TableDefinition(
				name: 'ecommerce_subscription_dunning_attempts',
				owner: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Subscription Dunning Attempts',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('subscription_id', 'bigint', 'Subscription ID'),
					new TableColumnDefinition('cycle_id', 'bigint', 'Cycle ID'),
					new TableColumnDefinition('attempt_number', 'integer', 'Attempt Number'),
					new TableColumnDefinition('source', 'string', 'Source'),
					new TableColumnDefinition('idempotency_key', 'string', 'Idempotency Key'),
					new TableColumnDefinition('gateway_code', 'string', 'Gateway Code'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('decline_type', 'string', 'Decline Type'),
					new TableColumnDefinition('decline_code', 'string', 'Decline Code'),
					new TableColumnDefinition('failure_message', 'string', 'Failure Message', sensitive: true),
					new TableColumnDefinition('gateway_reference', 'string', 'Gateway Reference', sensitive: true),
					new TableColumnDefinition('email_sender_key', 'string', 'Email Sender Key'),
					new TableColumnDefinition('email_sent_at', 'datetime', 'Email Sent At'),
					new TableColumnDefinition('attempted_at', 'datetime', 'Attempted At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_subscription_card_update_tokens',
				owner: EcommerceSubscriptionsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Subscription Card Update Tokens',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('subscription_id', 'bigint', 'Subscription ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('token_hash', 'string', 'Token Hash', sensitive: true),
					new TableColumnDefinition('hosted_session_id', 'string', 'Hosted Session ID', sensitive: true),
					new TableColumnDefinition('merchant_reference', 'string', 'Merchant Reference', sensitive: true),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
					new TableColumnDefinition('used_at', 'datetime', 'Used At'),
					new TableColumnDefinition('revoked_at', 'datetime', 'Revoked At'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
		];
	}
}
