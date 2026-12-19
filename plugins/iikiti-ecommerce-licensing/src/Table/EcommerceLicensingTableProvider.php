<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableForeignKey;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;

final class EcommerceLicensingTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_license_policies',
				owner: EcommerceLicensingBundle::PLUGIN_SLUG,
				label: 'E-Commerce License Policies',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('product_id', 'bigint', 'Product ID'),
					new TableColumnDefinition('variant_id', 'bigint', 'Variant ID'),
					new TableColumnDefinition('key_prefix', 'string', 'Key Prefix'),
					new TableColumnDefinition('max_seats', 'integer', 'Max Seats'),
					new TableColumnDefinition('activation_mode', 'string', 'Activation Mode'),
					new TableColumnDefinition('validity_days', 'integer', 'Validity Days'),
					new TableColumnDefinition('offline_lease_ttl_seconds', 'integer', 'Offline Lease TTL (s)'),
					new TableColumnDefinition('allow_customer_deactivation', 'boolean', 'Allow Customer Deactivation'),
					new TableColumnDefinition('include_key_in_email', 'boolean', 'Include Key In Email'),
					new TableColumnDefinition('subscription_plan_id', 'bigint', 'Subscription Plan ID'),
					new TableColumnDefinition('entitlements_json', 'json', 'Entitlements'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
				foreignKeys: [
					new TableForeignKey('product_id', 'object:product', nullable: false),
				],
			),
			new TableDefinition(
				name: 'ecommerce_licenses',
				owner: EcommerceLicensingBundle::PLUGIN_SLUG,
				label: 'E-Commerce Software Licenses',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('policy_id', 'bigint', 'Policy ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('order_item_id', 'bigint', 'Order Item ID'),
					new TableColumnDefinition('sequence_index', 'integer', 'Sequence Index'),
					new TableColumnDefinition('subscription_id', 'bigint', 'Subscription ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('customer_email', 'string', 'Customer Email', sensitive: true),
					new TableColumnDefinition('key_hash', 'string', 'Key Hash', sensitive: true),
					new TableColumnDefinition('hash_key_id', 'string', 'Hash Key ID', sensitive: true),
					new TableColumnDefinition('encryption_key_id', 'string', 'Encryption Key ID', sensitive: true),
					new TableColumnDefinition('key_ciphertext', 'text', 'Key Ciphertext', sensitive: true),
					new TableColumnDefinition('key_last4', 'string', 'Key Last 4'),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('max_seats', 'integer', 'Max Seats'),
					new TableColumnDefinition('active_seats_count', 'integer', 'Active Seats Count'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
					new TableColumnDefinition('grace_until', 'datetime', 'Grace Until'),
					new TableColumnDefinition('entitlements_json', 'json', 'Entitlements'),
					new TableColumnDefinition('metadata_json', 'json', 'Metadata'),
					new TableColumnDefinition('issued_at', 'datetime', 'Issued At'),
					new TableColumnDefinition('revoked_at', 'datetime', 'Revoked At'),
					new TableColumnDefinition('revocation_reason', 'string', 'Revocation Reason'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_license_activations',
				owner: EcommerceLicensingBundle::PLUGIN_SLUG,
				label: 'E-Commerce License Activations',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('license_id', 'bigint', 'License ID'),
					new TableColumnDefinition('machine_fingerprint_hash', 'string', 'Machine Fingerprint Hash', sensitive: true),
					new TableColumnDefinition('device_label', 'string', 'Device Label'),
					new TableColumnDefinition('ip_hash', 'string', 'IP Hash', sensitive: true),
					new TableColumnDefinition('user_agent', 'string', 'User Agent', sensitive: true),
					new TableColumnDefinition('activated_at', 'datetime', 'Activated At'),
					new TableColumnDefinition('last_heartbeat_at', 'datetime', 'Last Heartbeat At'),
					new TableColumnDefinition('deactivated_at', 'datetime', 'Deactivated At'),
					new TableColumnDefinition('deactivated_by', 'string', 'Deactivated By'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_license_signing_keys',
				owner: EcommerceLicensingBundle::PLUGIN_SLUG,
				label: 'E-Commerce License Signing Keys',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('kid', 'string', 'Key ID'),
					new TableColumnDefinition('public_key_b64', 'string', 'Public Key (Base64URL)'),
					new TableColumnDefinition('encryption_key_id', 'string', 'Encryption Key ID', sensitive: true),
					new TableColumnDefinition('private_key_ciphertext', 'text', 'Private Key Ciphertext', sensitive: true),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('rotated_at', 'datetime', 'Rotated At'),
				],
			),
		];
	}
}
