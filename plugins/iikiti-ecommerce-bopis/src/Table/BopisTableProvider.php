<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableForeignKey;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;

final class BopisTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_bopis_locations',
				owner: EcommerceBopisBundle::PLUGIN_SLUG,
				label: 'E-Commerce BOPIS Locations',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('business_location_id', 'bigint', 'Business Location ID'),
					new TableColumnDefinition('warehouse_id', 'bigint', 'Warehouse ID'),
					new TableColumnDefinition('pickup_enabled', 'boolean', 'Pickup Enabled'),
					new TableColumnDefinition('pos_enabled', 'boolean', 'POS Enabled'),
					new TableColumnDefinition('prep_lead_time_minutes', 'integer', 'Prep Lead Time (min)'),
					new TableColumnDefinition('pickup_slot_duration_minutes', 'integer', 'Slot Duration (min)'),
					new TableColumnDefinition('max_orders_per_slot', 'integer', 'Max Orders Per Slot'),
					new TableColumnDefinition('max_advance_days', 'integer', 'Max Advance Days'),
					new TableColumnDefinition('pickup_hold_days', 'integer', 'Pickup Hold Days'),
					new TableColumnDefinition('pickup_fee_minor', 'integer', 'Pickup Fee Minor'),
					new TableColumnDefinition('pickup_hours_override_json', 'json', 'Pickup Hours Override'),
					new TableColumnDefinition('pickup_instructions', 'text', 'Pickup Instructions'),
				],
				foreignKeys: [
					new TableForeignKey('business_location_id', 'object:business_location', nullable: false),
					new TableForeignKey('warehouse_id', 'table:ecommerce_warehouses', nullable: true),
				],
			),
			new TableDefinition(
				name: 'ecommerce_bopis_pickups',
				owner: EcommerceBopisBundle::PLUGIN_SLUG,
				label: 'E-Commerce BOPIS Pickups',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('order_number', 'string', 'Order Number'),
					new TableColumnDefinition('business_location_id', 'bigint', 'Business Location ID'),
					new TableColumnDefinition('warehouse_id', 'bigint', 'Warehouse ID'),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('pickup_window_start', 'datetime', 'Pickup Window Start'),
					new TableColumnDefinition('pickup_window_end', 'datetime', 'Pickup Window End'),
					new TableColumnDefinition('pickup_code_hash', 'string', 'Pickup Code Hash', sensitive: true),
					new TableColumnDefinition('pickup_person_name', 'string', 'Pickup Person Name', sensitive: true),
					new TableColumnDefinition('pickup_person_email', 'string', 'Pickup Person Email', sensitive: true),
					new TableColumnDefinition('ready_at', 'datetime', 'Ready At'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
					new TableColumnDefinition('picked_up_at', 'datetime', 'Picked Up At'),
					new TableColumnDefinition('handed_over_by_user_id', 'bigint', 'Handed Over By User ID'),
					new TableColumnDefinition('notes', 'text', 'Notes', sensitive: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_pos_terminals',
				owner: EcommerceBopisBundle::PLUGIN_SLUG,
				label: 'E-Commerce POS Terminals',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('business_location_id', 'bigint', 'Business Location ID'),
					new TableColumnDefinition('warehouse_id', 'bigint', 'Warehouse ID'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('driver_code', 'string', 'Driver Code'),
					new TableColumnDefinition('external_terminal_id', 'string', 'External Terminal ID', sensitive: true),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('last_seen_at', 'datetime', 'Last Seen At'),
				],
				foreignKeys: [
					new TableForeignKey('business_location_id', 'object:business_location', nullable: false),
					new TableForeignKey('warehouse_id', 'table:ecommerce_warehouses', nullable: false),
				],
			),
			new TableDefinition(
				name: 'ecommerce_pos_sessions',
				owner: EcommerceBopisBundle::PLUGIN_SLUG,
				label: 'E-Commerce POS Sessions',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('business_location_id', 'bigint', 'Business Location ID'),
					new TableColumnDefinition('warehouse_id', 'bigint', 'Warehouse ID'),
					new TableColumnDefinition('terminal_id', 'bigint', 'Terminal ID'),
					new TableColumnDefinition('opened_by_user_id', 'bigint', 'Opened By User ID'),
					new TableColumnDefinition('closed_by_user_id', 'bigint', 'Closed By User ID'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('opening_cash_minor', 'bigint', 'Opening Cash Minor'),
					new TableColumnDefinition('expected_cash_minor', 'bigint', 'Expected Cash Minor'),
					new TableColumnDefinition('counted_cash_minor', 'bigint', 'Counted Cash Minor'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('opened_at', 'datetime', 'Opened At'),
					new TableColumnDefinition('closed_at', 'datetime', 'Closed At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_pos_terminal_checkouts',
				owner: EcommerceBopisBundle::PLUGIN_SLUG,
				label: 'E-Commerce POS Terminal Checkouts',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('pos_session_id', 'bigint', 'POS Session ID'),
					new TableColumnDefinition('terminal_id', 'bigint', 'Terminal ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('payment_transaction_id', 'bigint', 'Payment Transaction ID'),
					new TableColumnDefinition('driver_code', 'string', 'Driver Code'),
					new TableColumnDefinition('idempotency_key', 'string', 'Idempotency Key', sensitive: true),
					new TableColumnDefinition('external_checkout_id', 'string', 'External Checkout ID', sensitive: true),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('amount_minor', 'bigint', 'Amount Minor'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('tender_type', 'string', 'Tender Type'),
					new TableColumnDefinition('cash_tendered_minor', 'bigint', 'Cash Tendered Minor'),
					new TableColumnDefinition('cash_change_minor', 'bigint', 'Cash Change Minor'),
					new TableColumnDefinition('failure_reason', 'text', 'Failure Reason'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('completed_at', 'datetime', 'Completed At'),
				],
			),
		];
	}
}
