<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\PopupsAndBanners\PopupsAndBannersBundle;

final class PopupsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'popup_daily_rollups',
				owner: PopupsAndBannersBundle::PLUGIN_SLUG,
				label: 'Popup Daily Rollups',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('campaign_id', 'bigint', 'Campaign ID'),
					new TableColumnDefinition('variant_key', 'string', 'Variant Key'),
					new TableColumnDefinition('rollup_date', 'date', 'Rollup Date'),
					new TableColumnDefinition('impressions', 'bigint', 'Impressions'),
					new TableColumnDefinition('dismissals', 'bigint', 'Dismissals'),
					new TableColumnDefinition('clicks', 'bigint', 'Clicks'),
					new TableColumnDefinition('conversions', 'bigint', 'Conversions'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'popup_campaign_slug_registry',
				owner: PopupsAndBannersBundle::PLUGIN_SLUG,
				label: 'Popup Campaign Slug Registry',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('slug', 'string', 'Slug'),
					new TableColumnDefinition('campaign_id', 'bigint', 'Campaign ID'),
				],
			),
		];
	}
}
