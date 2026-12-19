<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommercePayments\EcommercePaymentsBundle;

final class EcommercePaymentsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_payment_transactions',
				owner: EcommercePaymentsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Payment Transactions',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('source_type', 'string', 'Source Type'),
					new TableColumnDefinition('source_reference', 'string', 'Source Reference'),
					new TableColumnDefinition('gateway_code', 'string', 'Gateway Code'),
					new TableColumnDefinition('idempotency_key', 'string', 'Idempotency Key'),
					new TableColumnDefinition('amount_minor', 'bigint', 'Amount Minor'),
					new TableColumnDefinition('refunded_minor', 'bigint', 'Refunded Minor'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('gateway_reference', 'string', 'Gateway Reference', sensitive: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_payment_method_configs',
				owner: EcommercePaymentsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Payment Method Configs',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('gateway_code', 'string', 'Gateway Code'),
					new TableColumnDefinition('display_name', 'string', 'Display Name'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('capture_mode', 'string', 'Capture Mode'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_payment_webhook_events',
				owner: EcommercePaymentsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Payment Webhook Events',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('gateway_code', 'string', 'Gateway Code'),
					new TableColumnDefinition('external_event_id', 'string', 'External Event ID'),
					new TableColumnDefinition('event_type', 'string', 'Event Type'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('received_at', 'datetime', 'Received At'),
					new TableColumnDefinition('processed_at', 'datetime', 'Processed At'),
					new TableColumnDefinition('summary_json', 'json', 'Redacted Summary', sensitive: true),
				],
			),
		];
	}
}
