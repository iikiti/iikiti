<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceShippingCarriers\EcommerceShippingCarriersBundle;

final class ShippingCarriersTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_carrier_configs',
				owner: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
				label: 'E-Commerce Carrier Configs',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('carrier_code', 'string', 'Carrier Code'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('environment', 'string', 'Environment'),
					new TableColumnDefinition('fallback_policy', 'string', 'Fallback Policy'),
					new TableColumnDefinition('default_label_format', 'string', 'Default Label Format'),
					new TableColumnDefinition('default_parcel_json', 'json', 'Default Parcel'),
					new TableColumnDefinition('origin_address_json', 'json', 'Origin Address'),
					new TableColumnDefinition('allowed_services_json', 'json', 'Allowed Services'),
					new TableColumnDefinition('rate_markup_minor', 'integer', 'Rate Markup Minor'),
					new TableColumnDefinition('rate_markup_bps', 'integer', 'Rate Markup BPS'),
					new TableColumnDefinition('label_retention_days', 'integer', 'Label Retention Days'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_shipping_labels',
				owner: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
				label: 'E-Commerce Shipping Labels',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('shipment_id', 'bigint', 'Shipment ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('carrier_code', 'string', 'Carrier Code'),
					new TableColumnDefinition('service_code', 'string', 'Service Code'),
					new TableColumnDefinition('external_shipment_id', 'string', 'External Shipment ID'),
					new TableColumnDefinition('external_rate_id', 'string', 'External Rate ID'),
					new TableColumnDefinition('tracking_number', 'string', 'Tracking Number', sensitive: true),
					new TableColumnDefinition('tracking_url', 'string', 'Tracking URL'),
					new TableColumnDefinition('label_format', 'string', 'Label Format'),
					new TableColumnDefinition('storage_path', 'string', 'Storage Path', sensitive: true),
					new TableColumnDefinition('sha256_hash', 'string', 'SHA-256 Hash'),
					new TableColumnDefinition('file_size_bytes', 'integer', 'File Size Bytes'),
					new TableColumnDefinition('cost_minor', 'bigint', 'Cost Minor'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('purchased_at', 'datetime', 'Purchased At'),
					new TableColumnDefinition('voided_at', 'datetime', 'Voided At'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_shipping_tracking_events',
				owner: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
				label: 'E-Commerce Shipping Tracking Events',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('shipment_id', 'bigint', 'Shipment ID'),
					new TableColumnDefinition('carrier_code', 'string', 'Carrier Code'),
					new TableColumnDefinition('tracking_number', 'string', 'Tracking Number', sensitive: true),
					new TableColumnDefinition('external_event_id', 'string', 'External Event ID'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('raw_status', 'string', 'Raw Status'),
					new TableColumnDefinition('message', 'string', 'Message'),
					new TableColumnDefinition('location', 'string', 'Location'),
					new TableColumnDefinition('occurred_at', 'datetime', 'Occurred At'),
					new TableColumnDefinition('received_at', 'datetime', 'Received At'),
				],
			),
		];
	}
}
