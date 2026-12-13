<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceGiftCards\EcommerceGiftCardsBundle;

final class GiftCardsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_gift_cards',
				owner: EcommerceGiftCardsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Gift Cards',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('code_hash', 'string', 'Code Hash', sensitive: true),
					new TableColumnDefinition('code_last4', 'string', 'Code Last 4'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('balance_minor', 'bigint', 'Balance Minor'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('recipient_email', 'string', 'Recipient Email', sensitive: true),
				],
			),
			new TableDefinition(
				name: 'ecommerce_store_credit_accounts',
				owner: EcommerceGiftCardsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Store Credit Accounts',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('user_id', 'bigint', 'User ID'),
					new TableColumnDefinition('currency_code', 'string', 'Currency Code'),
					new TableColumnDefinition('balance_minor', 'bigint', 'Balance Minor'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_credit_ledger',
				owner: EcommerceGiftCardsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Credit Ledger',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('instrument_type', 'string', 'Instrument Type'),
					new TableColumnDefinition('instrument_id', 'bigint', 'Instrument ID'),
					new TableColumnDefinition('delta_minor', 'bigint', 'Delta Minor'),
					new TableColumnDefinition('balance_after_minor', 'bigint', 'Balance After Minor'),
					new TableColumnDefinition('reason', 'string', 'Reason'),
					new TableColumnDefinition('idempotency_key', 'string', 'Idempotency Key'),
				],
			),
		];
	}
}
