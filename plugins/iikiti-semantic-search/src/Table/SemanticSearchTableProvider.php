<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;

final class SemanticSearchTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	public static function getTables(): array
	{
		return [
			self::embeddingsDefinition(),
		];
	}

	public static function embeddingsDefinition(): TableDefinition
	{
		return new TableDefinition(
			name: 'search_embeddings',
			owner: 'iikiti-semantic-search',
			label: 'Search Embeddings',
			primaryKeyColumns: ['index_slug', 'object_type', 'object_id', 'chunk_index', 'provider', 'model', 'dimensions'],
			autoIncrementPrimaryKey: false,
			exportPolicy: TableExportPolicy::EXCLUDED,
			auditPolicy: TableAuditPolicy::DISABLED,
		);
	}
}
