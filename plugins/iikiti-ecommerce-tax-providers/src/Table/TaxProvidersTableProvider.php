<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceTaxProviders\EcommerceTaxProvidersBundle;

final class TaxProvidersTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_tax_provider_configs',
				owner: EcommerceTaxProvidersBundle::PLUGIN_SLUG,
				label: 'E-Commerce Tax Provider Configs',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('provider_code', 'string', 'Provider Code'),
					new TableColumnDefinition('environment', 'string', 'Environment'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('fallback_policy', 'string', 'Fallback Policy'),
					new TableColumnDefinition('commit_transactions', 'boolean', 'Commit Transactions'),
					new TableColumnDefinition('vat_validation_enabled', 'boolean', 'VAT Validation Enabled'),
					new TableColumnDefinition('vat_reverse_charge_enabled', 'boolean', 'VAT Reverse Charge Enabled'),
					new TableColumnDefinition('seller_country_code', 'string', 'Seller Country'),
					new TableColumnDefinition('origin_address_json', 'json', 'Origin Address'),
					new TableColumnDefinition('provider_options_json', 'json', 'Provider Options'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_tax_transactions',
				owner: EcommerceTaxProvidersBundle::PLUGIN_SLUG,
				label: 'E-Commerce Tax Transactions',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('order_id', 'bigint', 'Order ID'),
					new TableColumnDefinition('order_number', 'string', 'Order Number'),
					new TableColumnDefinition('provider_code', 'string', 'Provider Code'),
					new TableColumnDefinition('external_calculation_id', 'string', 'External Calculation ID'),
					new TableColumnDefinition('external_transaction_id', 'string', 'External Transaction ID'),
					new TableColumnDefinition('state', 'string', 'State'),
					new TableColumnDefinition('total_tax_minor', 'bigint', 'Total Tax Minor'),
					new TableColumnDefinition('currency_code', 'string', 'Currency'),
					new TableColumnDefinition('vat_reverse_charge', 'boolean', 'VAT Reverse Charge'),
					new TableColumnDefinition('customer_vat_id', 'string', 'Customer VAT ID', sensitive: true),
					new TableColumnDefinition('last_error', 'string', 'Last Error'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_vat_validations',
				owner: EcommerceTaxProvidersBundle::PLUGIN_SLUG,
				label: 'E-Commerce VAT Validation Cache',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('country_code', 'string', 'Country Code'),
					new TableColumnDefinition('vat_number', 'string', 'VAT Number', sensitive: true),
					new TableColumnDefinition('valid', 'boolean', 'Valid'),
					new TableColumnDefinition('trader_name', 'string', 'Trader Name', sensitive: true),
					new TableColumnDefinition('trader_address', 'text', 'Trader Address', sensitive: true),
					new TableColumnDefinition('source', 'string', 'Source'),
					new TableColumnDefinition('request_identifier', 'string', 'Request Identifier'),
					new TableColumnDefinition('validated_at', 'datetime', 'Validated At'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
				],
			),
		];
	}
}
