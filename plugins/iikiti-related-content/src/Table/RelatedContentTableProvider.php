<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\RelatedContent\RelatedContentBundle;

final class RelatedContentTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'related_content_links',
				owner: RelatedContentBundle::PLUGIN_SLUG,
				label: 'Related Content Links',
				primaryKeyColumns: ['id'],
				autoIncrementPrimaryKey: true,
				siteColumn: 'site_id',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('source_object_id', 'bigint', 'Source Object ID'),
					new TableColumnDefinition('target_object_id', 'bigint', 'Target Object ID'),
					new TableColumnDefinition('relation_kind', 'string', 'Relation Kind'),
					new TableColumnDefinition('position', 'integer', 'Position'),
					new TableColumnDefinition('created_by', 'bigint', 'Created By'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(
				name: 'related_suggestions',
				owner: RelatedContentBundle::PLUGIN_SLUG,
				label: 'Related Content Suggestions',
				primaryKeyColumns: ['id'],
				autoIncrementPrimaryKey: true,
				siteColumn: 'site_id',
				exportPolicy: TableExportPolicy::EXCLUDED,
				auditPolicy: TableAuditPolicy::ENABLED,
			),
			new TableDefinition(
				name: 'related_term_rules',
				owner: RelatedContentBundle::PLUGIN_SLUG,
				label: 'Related Content Term Rules',
				primaryKeyColumns: ['id'],
				autoIncrementPrimaryKey: true,
				siteColumn: 'site_id',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('source_term_id', 'bigint', 'Source Term ID'),
					new TableColumnDefinition('target_term_id', 'bigint', 'Target Term ID'),
					new TableColumnDefinition('position', 'integer', 'Position'),
					new TableColumnDefinition('max_items', 'integer', 'Max Items'),
					new TableColumnDefinition('is_enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
		];
	}
}
