<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Reference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Content\Reference\EntityDescriptorResolverInterface;
use iikiti\CMS\Content\Reference\EntityRef;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\RelatedContent\RelatedContentBundle;

/**
 * Resolves `related_content_links` source IDs into human-readable `EntityRef`
 * descriptors for the unified "Where is this used?" dependency graph.
 */
final readonly class RelatedContentDescriptorResolver implements EntityDescriptorResolverInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return RelatedContentBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getSupportedTypes(): array
	{
		return ['related_content_links'];
	}

	#[\Override]
	public function resolveBatch(string $type, array $ids, ?int $siteId = null): array
	{
		$intIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
		if ('related_content_links' !== $type || [] === $intIds) {
			return [];
		}

		$lookupTable = $this->tableNames->resolve('object_lookup');
		$propsTable = $this->tableNames->resolve('object_properties');
		$siteClause = null !== $siteId && $siteId > 0 ? ' AND o.site_id = :site_id' : '';
		$params = ['ids' => $intIds];
		if ('' !== $siteClause) {
			$params['site_id'] = $siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT o.id, o.site_id, lower(o.type) AS obj_type, '.
				'COALESCE('.
				"  (SELECT p.value FROM %s p WHERE p.object_id = o.id AND p.secret = FALSE AND p.name IN ('title', 'page_title', 'asset_title') LIMIT 1), ".
				"  o.asset_title, o.ecom_slug, o.evt_slug, '#' || o.id::text".
				') AS raw_title '.
				'FROM %s o WHERE o.id IN (:ids)%s',
				$propsTable,
				$lookupTable,
				$siteClause,
			),
			$params,
			['ids' => ArrayParameterType::INTEGER],
		);

		$refs = [];
		foreach ($rows as $row) {
			$id = (int) $row['id'];
			$rawTitle = (string) ($row['raw_title'] ?? ('#'.$id));
			$decoded = json_decode($rawTitle, true);
			$title = is_string($decoded) && '' !== trim($decoded) ? trim($decoded) : trim($rawTitle, " \t\n\r\0\x0B\"");
			$refs[(string) $id] = new EntityRef(
				type: 'related_content_links',
				id: (string) $id,
				siteId: (int) ($row['site_id'] ?? 0),
				label: '' !== $title ? $title : 'Object #'.$id,
				adminUrl: '#/related-content?objectId='.$id,
			);
		}

		return $refs;
	}

	#[\Override]
	public function resolveByKey(string $type, string $key, int $siteId): ?EntityRef
	{
		if ('related_content_links' !== $type || !ctype_digit($key)) {
			return null;
		}
		$batch = $this->resolveBatch($type, [$key], $siteId);

		return $batch[$key] ?? null;
	}
}
