<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceTax\EcommerceTaxBundle;

final class EcommerceTaxTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_tax_classes',
				owner: EcommerceTaxBundle::PLUGIN_SLUG,
				label: 'E-Commerce Tax Classes',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('code', 'string', 'Code'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('is_default', 'boolean', 'Is Default'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_tax_jurisdiction_rates',
				owner: EcommerceTaxBundle::PLUGIN_SLUG,
				label: 'E-Commerce Tax Jurisdiction Rates',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('source_code', 'string', 'Source Code'),
					new TableColumnDefinition('tax_class_code', 'string', 'Tax Class Code'),
					new TableColumnDefinition('level', 'string', 'Jurisdiction Level'),
					new TableColumnDefinition('country_code', 'string', 'Country Code'),
					new TableColumnDefinition('region_code', 'string', 'Region Code'),
					new TableColumnDefinition('postal_prefix', 'string', 'Postal Prefix'),
					new TableColumnDefinition('rate_ppm', 'integer', 'Rate (PPM)'),
					new TableColumnDefinition('is_compound', 'boolean', 'Is Compound'),
					new TableColumnDefinition('priority', 'integer', 'Priority'),
					new TableColumnDefinition('effective_from', 'datetime', 'Effective From'),
					new TableColumnDefinition('effective_to', 'datetime', 'Effective To'),
					new TableColumnDefinition('label', 'string', 'Label'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_tax_source_configs',
				owner: EcommerceTaxBundle::PLUGIN_SLUG,
				label: 'E-Commerce Tax Source Configs',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('source_code', 'string', 'Source Code'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('endpoint_url', 'string', 'Endpoint URL'),
					new TableColumnDefinition('check_interval_hours', 'integer', 'Check Interval Hours'),
					new TableColumnDefinition('etag', 'string', 'ETag'),
					new TableColumnDefinition('last_modified_header', 'string', 'Last-Modified Header'),
					new TableColumnDefinition('dataset_version', 'string', 'Dataset Version'),
					new TableColumnDefinition('last_checked_at', 'datetime', 'Last Checked At'),
					new TableColumnDefinition('last_synced_at', 'datetime', 'Last Synced At'),
					new TableColumnDefinition('last_status', 'string', 'Last Status'),
					new TableColumnDefinition('last_error', 'text', 'Last Error', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'ecommerce_tax_exemptions',
				owner: EcommerceTaxBundle::PLUGIN_SLUG,
				label: 'E-Commerce Tax Exemptions',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('user_group_id', 'bigint', 'User Group ID'),
					new TableColumnDefinition('country_code', 'string', 'Country Code'),
					new TableColumnDefinition('region_code', 'string', 'Region Code'),
					new TableColumnDefinition('certificate_ref', 'string', 'Certificate Ref', sensitive: true),
					new TableColumnDefinition('verified_at', 'datetime', 'Verified At'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
				],
			),
		];
	}
}
