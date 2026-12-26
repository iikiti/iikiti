<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Reference;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\RelatedContent\RelatedContentBundle;

/**
 * Contributes outgoing `related_content_links` edges to the unified `entity_references` index.
 */
final readonly class RelatedContentReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'plugin_related_content';
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return RelatedContentBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getSupportedSourceTypes(): array
	{
		return ['related_content_links'];
	}

	#[\Override]
	public function getSourceEntityClasses(): array
	{
		return [];
	}

	#[\Override]
	public function resolveEntitySource(object $entity): ?array
	{
		return null;
	}

	#[\Override]
	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		if ('related_content_links' !== $sourceType || !is_numeric($sourceId) || (int) $sourceId <= 0) {
			return [];
		}

		$linksTable = $this->tableNames->resolve('related_content_links');
		$lookupTable = $this->tableNames->resolve('object_lookup');

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT l.target_object_id, l.relation_kind, lower(o.type) AS target_type '.
				'FROM %s l '.
				'INNER JOIN %s o ON o.id = l.target_object_id '.
				'WHERE l.site_id = :site_id AND l.source_object_id = :source_id',
				$linksTable,
				$lookupTable,
			),
			['site_id' => $siteId, 'source_id' => (int) $sourceId],
		);

		$refs = [];
		foreach ($rows as $row) {
			$targetId = (string) ($row['target_object_id'] ?? '');
			$targetType = (string) ($row['target_type'] ?? '');
			$kind = (string) ($row['relation_kind'] ?? 'related');
			if ('' === $targetId || '' === $targetType) {
				continue;
			}
			$refs[] = new ExtractedReference(
				targetType: EntityReferenceTypeAliases::normalize($targetType),
				targetId: $targetId,
				relationType: 'related_content.'.$kind,
			);
		}

		return $refs;
	}

	#[\Override]
	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$linksTable = $this->tableNames->resolve('related_content_links');
		$where = null !== $siteId && $siteId > 0 ? 'WHERE site_id = :site_id' : '';
		$params = null !== $siteId && $siteId > 0 ? ['site_id' => $siteId] : [];

		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT DISTINCT site_id, source_object_id FROM %s %s ORDER BY site_id ASC, source_object_id ASC', $linksTable, $where),
			$params,
		);

		foreach ($rows as $row) {
			yield [
				'sourceType' => 'related_content_links',
				'sourceId' => (string) $row['source_object_id'],
				'siteId' => (int) $row['site_id'],
			];
		}
	}
}
