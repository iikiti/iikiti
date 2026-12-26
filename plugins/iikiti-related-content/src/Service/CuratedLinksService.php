<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\Extension\RelatedContent\Cache\RelatedContentLinkGenerationMarker;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use iikiti\Extension\RelatedContent\Pipeline\RelatedContentPipelineProvider;

/**
 * Manages curated `related_content_links` (`related`, `goes_with`, `exclude`).
 *
 * - `related` is stored as two directed rows written in one transaction using
 *   `INSERT ... ON CONFLICT DO NOTHING` so concurrent PUTs never fail with a 500.
 * - `goes_with` and `exclude` are directional and never mirrored.
 * - Every write validates targets via `RelatedSiteScope` (with `SiteFilter` disabled
 *   around the batch load so cross-site granted DAM assets are accepted), enforces
 *   a cap of 24 per kind, checks optimistic `If-Match` set hashes, bumps the generation,
 *   invalidates `RenderedFragmentCache` tags for both endpoints, records an audit entry,
 *   and dispatches `related_content.links_changed` post-commit.
 */
final readonly class CuratedLinksService
{
	public const MAX_LINKS_PER_KIND = 24;
	public const KIND_EXCLUDE = 'exclude';

	/** @var list<string> */
	public const VALID_STORAGE_KINDS = ['related', 'goes_with', 'exclude'];

	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private RelatedSiteScope $siteScope,
		private DatabaseCacheManager $cacheManager,
		private RenderedFragmentCache $renderedFragmentCache,
		private AuditRecorder $auditRecorder,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * @return list<int> Ordered target object IDs
	 */
	public function getLinkIds(int $siteId, int $sourceObjectId, string $storageKind): array
	{
		if ($siteId <= 0 || $sourceObjectId <= 0 || !in_array($storageKind, self::VALID_STORAGE_KINDS, true)) {
			return [];
		}

		$table = $this->tableNames->resolve('related_content_links');
		$rows = $this->connection->fetchFirstColumn(
			sprintf(
				'SELECT target_object_id FROM %s WHERE site_id = :site_id AND source_object_id = :source_id AND relation_kind = :kind ORDER BY position ASC, id ASC',
				$table,
			),
			[
				'site_id' => $siteId,
				'source_id' => $sourceObjectId,
				'kind' => $storageKind,
			],
		);

		return array_map(static fn (int|string $id): int => (int) $id, $rows);
	}

	/**
	 * @return array{related: list<int>, goes_with: list<int>, exclude: list<int>, etag: string}
	 */
	public function getLinksForObject(int $siteId, int $sourceObjectId): array
	{
		$related = $this->getLinkIds($siteId, $sourceObjectId, RelationKind::Related->value);
		$goesWith = $this->getLinkIds($siteId, $sourceObjectId, RelationKind::GoesWith->value);
		$exclude = $this->getLinkIds($siteId, $sourceObjectId, self::KIND_EXCLUDE);

		return [
			'related' => $related,
			'goes_with' => $goesWith,
			'exclude' => $exclude,
			'etag' => $this->computeSetHash($related, $goesWith, $exclude),
		];
	}

	/**
	 * Replaces the source object's links for one storage kind (`related`, `goes_with`, `exclude`).
	 *
	 * @param list<int> $targetIds
	 *
	 * @return array{related: list<int>, goes_with: list<int>, exclude: list<int>, etag: string}
	 *
	 * @throws \InvalidArgumentException When validation fails
	 * @throws \RuntimeException         When optimistic lock (`$expectedEtag`) mismatches
	 */
	public function replaceLinks(
		int $siteId,
		int $sourceObjectId,
		string $storageKind,
		array $targetIds,
		?string $expectedEtag = null,
		?User $actor = null,
	): array {
		if (!in_array($storageKind, self::VALID_STORAGE_KINDS, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported relation kind "%s".', $storageKind));
		}

		$normalizedTargets = [];
		foreach ($targetIds as $targetId) {
			if ($targetId > 0 && $targetId !== $sourceObjectId && !in_array($targetId, $normalizedTargets, true)) {
				$normalizedTargets[] = $targetId;
			}
		}
		if (count($normalizedTargets) > self::MAX_LINKS_PER_KIND) {
			throw new \InvalidArgumentException(sprintf('At most %d links are allowed per kind.', self::MAX_LINKS_PER_KIND));
		}

		$allIdsToLoad = array_values(array_unique(array_merge([$sourceObjectId], $normalizedTargets)));
		$loadedById = $this->loadWithoutSiteFilter($allIdsToLoad);
		$source = $loadedById[$sourceObjectId] ?? null;
		if (!$source instanceof DbObject || !$this->siteScope->isAllowed($source, $siteId)) {
			throw new \InvalidArgumentException('Source object does not exist or is not accessible in this site.');
		}

		if ([] !== $normalizedTargets) {
			$targetObjects = [];
			foreach ($normalizedTargets as $tid) {
				if (isset($loadedById[$tid])) {
					$targetObjects[] = $loadedById[$tid];
				}
			}
			$allowedTargets = $this->siteScope->filterAllowed($targetObjects, $siteId);
			$allowedIds = [];
			foreach ($allowedTargets as $target) {
				$allowedIds[(int) $target->getId()] = true;
			}
			foreach ($normalizedTargets as $tid) {
				if (!isset($allowedIds[$tid])) {
					throw new \InvalidArgumentException(sprintf('Target object %d is not allowed in site %d.', $tid, $siteId));
				}
			}
		}

		$currentState = $this->getLinksForObject($siteId, $sourceObjectId);
		if (null !== $expectedEtag && '' !== trim($expectedEtag) && trim($expectedEtag, '" ') !== $currentState['etag']) {
			throw new \RuntimeException('Link set has been modified concurrently; reload and retry.');
		}

		$previousIds = $currentState[$storageKind];
		$removedIds = array_values(array_diff($previousIds, $normalizedTargets));
		$addedIds = array_values(array_diff($normalizedTargets, $previousIds));
		$affectedObjectIds = array_values(array_unique(array_merge([$sourceObjectId], $previousIds, $normalizedTargets)));

		$table = $this->tableNames->resolve('related_content_links');
		$actorId = null !== $actor?->getId() ? (int) $actor->getId() : null;
		$isSymmetric = RelationKind::Related->value === $storageKind;

		$this->connection->transactional(function () use (
			$table,
			$siteId,
			$sourceObjectId,
			$storageKind,
			$normalizedTargets,
			$removedIds,
			$addedIds,
			$actorId,
			$isSymmetric,
		): void {
			$this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE site_id = :site_id AND source_object_id = :source_id AND relation_kind = :kind', $table),
				['site_id' => $siteId, 'source_id' => $sourceObjectId, 'kind' => $storageKind],
			);

			foreach ($normalizedTargets as $pos => $targetId) {
				$this->connection->executeStatement(
					sprintf(
						'INSERT INTO %s (site_id, source_object_id, target_object_id, relation_kind, position, created_by, created_at) '.
						'VALUES (:site_id, :source_id, :target_id, :kind, :pos, :actor_id, NOW()) '.
						'ON CONFLICT (source_object_id, target_object_id, relation_kind) DO UPDATE SET position = EXCLUDED.position',
						$table,
					),
					[
						'site_id' => $siteId,
						'source_id' => $sourceObjectId,
						'target_id' => $targetId,
						'kind' => $storageKind,
						'pos' => $pos,
						'actor_id' => $actorId,
					],
				);
			}

			if ($isSymmetric) {
				foreach ($addedIds as $targetId) {
					$nextPos = (int) $this->connection->fetchOne(
						sprintf('SELECT COALESCE(MAX(position) + 1, 0) FROM %s WHERE site_id = :site_id AND source_object_id = :target_id AND relation_kind = :kind', $table),
						['site_id' => $siteId, 'target_id' => $targetId, 'kind' => $storageKind],
					);
					$this->connection->executeStatement(
						sprintf(
							'INSERT INTO %s (site_id, source_object_id, target_object_id, relation_kind, position, created_by, created_at) '.
							'VALUES (:site_id, :target_id, :source_id, :kind, :pos, :actor_id, NOW()) '.
							'ON CONFLICT (source_object_id, target_object_id, relation_kind) DO NOTHING',
							$table,
						),
						[
							'site_id' => $siteId,
							'target_id' => $targetId,
							'source_id' => $sourceObjectId,
							'kind' => $storageKind,
							'pos' => $nextPos,
							'actor_id' => $actorId,
						],
					);
				}

				if ([] !== $removedIds) {
					$this->connection->executeStatement(
						sprintf('DELETE FROM %s WHERE site_id = :site_id AND source_object_id IN (:removed_ids) AND target_object_id = :source_id AND relation_kind = :kind', $table),
						[
							'site_id' => $siteId,
							'removed_ids' => $removedIds,
							'source_id' => $sourceObjectId,
							'kind' => $storageKind,
						],
						['removed_ids' => ArrayParameterType::INTEGER],
					);
				}
			}
		});

		$this->cacheManager->bumpGeneration(RelatedContentLinkGenerationMarker::class);
		$tags = array_map(
			static fn (int $id): string => 'related_content.object.'.$id,
			$affectedObjectIds,
		);
		$this->renderedFragmentCache->invalidateTags($tags);

		$this->auditRecorder->record(
			summary: sprintf('Updated %s links for object #%d (%d targets)', $storageKind, $sourceObjectId, count($normalizedTargets)),
			action: 'related_links_set',
			objectType: 'related_content_links',
			objectId: $sourceObjectId,
			details: [
				'sourceObjectId' => $sourceObjectId,
				'relationKind' => $storageKind,
				'addedCount' => count($addedIds),
				'removedCount' => count($removedIds),
			],
			siteId: $siteId,
		);

		$this->pipelineDispatcher?->dispatch(
			siteId: $siteId,
			triggerKey: RelatedContentPipelineProvider::TRIGGER_LINKS_CHANGED,
			triggerPayload: [
				'site_id' => $siteId,
				'source_object_id' => $sourceObjectId,
				'relation_kind' => $storageKind,
			],
		);

		return $this->getLinksForObject($siteId, $sourceObjectId);
	}

	/**
	 * @param list<int> $ids
	 *
	 * @return array<int, DbObject>
	 */
	private function loadWithoutSiteFilter(array $ids): array
	{
		$byId = [];
		foreach (UnscopedDbObjectLoader::loadMany($this->entityManager, $ids) as $obj) {
			$oid = $obj->getId();
			if (null !== $oid) {
				$byId[(int) $oid] = $obj;
			}
		}

		return $byId;
	}

	/**
	 * @param list<int> $related
	 * @param list<int> $goesWith
	 * @param list<int> $exclude
	 */
	private function computeSetHash(array $related, array $goesWith, array $exclude): string
	{
		return substr(hash('sha256', json_encode([
			'related' => $related,
			'goes_with' => $goesWith,
			'exclude' => $exclude,
		], JSON_THROW_ON_ERROR)), 0, 16);
	}
}
