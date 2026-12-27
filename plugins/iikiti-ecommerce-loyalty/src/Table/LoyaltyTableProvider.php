<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;

final class LoyaltyTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_loyalty_programs',
				owner: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				label: 'E-Commerce Loyalty Programs',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('points_name', 'string', 'Points Name'),
					new TableColumnDefinition('base_currency_code', 'string', 'Base Currency Code'),
					new TableColumnDefinition('earn_points_per_unit', 'integer', 'Earn Points Per Unit'),
					new TableColumnDefinition('redeem_points_per_unit', 'integer', 'Redeem Points Per Unit'),
					new TableColumnDefinition('tier_basis', 'string', 'Tier Basis'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_loyalty_tiers',
				owner: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				label: 'E-Commerce Loyalty VIP Tiers',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('slug', 'string', 'Slug'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('rank_order', 'integer', 'Rank Order'),
					new TableColumnDefinition('threshold_value', 'bigint', 'Threshold Value'),
					new TableColumnDefinition('earn_multiplier_bps', 'integer', 'Earn Multiplier BPS'),
					new TableColumnDefinition('user_group_id', 'bigint', 'User Group ID'),
					new TableColumnDefinition('is_active', 'boolean', 'Active'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_loyalty_accounts',
				owner: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				label: 'E-Commerce Loyalty Accounts',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('balance_points', 'bigint', 'Balance Points'),
					new TableColumnDefinition('lifetime_earned_points', 'bigint', 'Lifetime Earned Points'),
					new TableColumnDefinition('lifetime_redeemed_points', 'bigint', 'Lifetime Redeemed Points'),
					new TableColumnDefinition('current_tier_id', 'bigint', 'Current Tier ID'),
					new TableColumnDefinition('birth_month', 'integer', 'Birth Month', sensitive: true),
					new TableColumnDefinition('birth_day', 'integer', 'Birth Day', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'ecommerce_loyalty_ledger',
				owner: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				label: 'E-Commerce Loyalty Ledger',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('account_id', 'bigint', 'Account ID'),
					new TableColumnDefinition('delta_points', 'bigint', 'Delta Points'),
					new TableColumnDefinition('balance_after_points', 'bigint', 'Balance After Points'),
					new TableColumnDefinition('remaining_points', 'bigint', 'Remaining Points'),
					new TableColumnDefinition('reason', 'string', 'Reason'),
					new TableColumnDefinition('idempotency_key', 'string', 'Idempotency Key'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_loyalty_lot_consumptions',
				owner: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				label: 'E-Commerce Loyalty Lot Consumptions',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('debit_ledger_id', 'bigint', 'Debit Ledger ID'),
					new TableColumnDefinition('earn_ledger_id', 'bigint', 'Earn Ledger ID'),
					new TableColumnDefinition('consumed_points', 'bigint', 'Consumed Points'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_loyalty_tier_history',
				owner: EcommerceLoyaltyBundle::PLUGIN_SLUG,
				label: 'E-Commerce Loyalty Tier History',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('account_id', 'bigint', 'Account ID'),
					new TableColumnDefinition('from_tier_id', 'bigint', 'From Tier ID'),
					new TableColumnDefinition('to_tier_id', 'bigint', 'To Tier ID'),
					new TableColumnDefinition('qualifying_value', 'bigint', 'Qualifying Value'),
					new TableColumnDefinition('reason', 'string', 'Reason'),
				],
			),
		];
	}
}
