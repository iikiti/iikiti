<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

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
use iikiti\Extension\RelatedContent\Cache\RelatedTermRuleGenerationMarker;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use iikiti\Extension\RelatedContent\Pipeline\RelatedContentPipelineProvider;

/**
 * Manages pending/approved/dismissed suggestions in `related_suggestions`.
 * Approving a suggestion re-validates the target via `RelatedSiteScope` (with
 * `SiteFilter` disabled around the load so granted DAM assets pass) and inserts
 * the link or term rule inside a single transaction.
 */
final readonly class RelatedSuggestionsService
{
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
	 * @return list<array<string, mixed>>
	 */
	public function listSuggestions(int $siteId, ?string $state = 'pending', ?int $sourceObjectId = null, int $limit = 50): array
	{
		if ($siteId <= 0) {
			return [];
		}

		$table = $this->tableNames->resolve('related_suggestions');
		$clauses = ['site_id = :site_id'];
		$params = ['site_id' => $siteId, 'limit' => max(1, min(100, $limit))];

		if (null !== $state && '' !== $state) {
			$clauses[] = 'state = :state';
			$params['state'] = $state;
		}
		if (null !== $sourceObjectId && $sourceObjectId > 0) {
			$clauses[] = 'source_object_id = :source_id';
			$params['source_id'] = $sourceObjectId;
		}

		return $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, source_object_id, target_object_id, source_term_id, target_term_id, relation_kind, origin, reason, state, created_at, decided_by, decided_at '.
				'FROM %s WHERE %s ORDER BY created_at DESC, id DESC LIMIT :limit',
				$table,
				implode(' AND ', $clauses),
			),
			$params,
		);
	}

	/**
	 * @return array{id: int, state: string}
	 */
	public function approve(int $siteId, int $suggestionId, ?User $actor = null): array
	{
		$table = $this->tableNames->resolve('related_suggestions');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT * FROM %s WHERE id = :id AND site_id = :site_id', $table),
			['id' => $suggestionId, 'site_id' => $siteId],
		);
		if (!is_array($row)) {
			throw new \InvalidArgumentException('Suggestion not found.');
		}
		if ('pending' !== ($row['state'] ?? '')) {
			throw new \RuntimeException('Suggestion has already been decided.');
		}

		$sourceId = (int) $row['source_object_id'];
		$targetId = null !== $row['target_object_id'] ? (int) $row['target_object_id'] : null;
		$sourceTermId = null !== $row['source_term_id'] ? (int) $row['source_term_id'] : null;
		$targetTermId = null !== $row['target_term_id'] ? (int) $row['target_term_id'] : null;
		$kind = (string) $row['relation_kind'];
		$actorId = null !== $actor?->getId() ? (int) $actor->getId() : null;

		if (null !== $targetId) {
			$target = $this->findWithoutSiteFilter($targetId);
			if (!$target instanceof DbObject || !$this->siteScope->isAllowed($target, $siteId)) {
				throw new \InvalidArgumentException('Suggested target object is no longer accessible in this site.');
			}
		}

		$affectedTags = ['related_content.object.'.$sourceId];
		$this->connection->transactional(function () use (
			$table,
			$siteId,
			$suggestionId,
			$sourceId,
			$targetId,
			$sourceTermId,
			$targetTermId,
			$kind,
			$actorId,
			&$affectedTags,
		): void {
			if (null !== $targetId && in_array($kind, ['related', 'goes_with'], true)) {
				$linksTable = $this->tableNames->resolve('related_content_links');
				$nextPos = (int) $this->connection->fetchOne(
					sprintf('SELECT COALESCE(MAX(position) + 1, 0) FROM %s WHERE site_id = :site_id AND source_object_id = :source_id AND relation_kind = :kind', $linksTable),
					['site_id' => $siteId, 'source_id' => $sourceId, 'kind' => $kind],
				);
				$this->connection->executeStatement(
					sprintf(
						'INSERT INTO %s (site_id, source_object_id, target_object_id, relation_kind, position, created_by, created_at) '.
						'VALUES (:site_id, :source_id, :target_id, :kind, :pos, :actor_id, NOW()) '.
						'ON CONFLICT (source_object_id, target_object_id, relation_kind) DO NOTHING',
						$linksTable,
					),
					[
						'site_id' => $siteId,
						'source_id' => $sourceId,
						'target_id' => $targetId,
						'kind' => $kind,
						'pos' => $nextPos,
						'actor_id' => $actorId,
					],
				);
				if (RelationKind::Related->value === $kind) {
					$mirrorPos = (int) $this->connection->fetchOne(
						sprintf('SELECT COALESCE(MAX(position) + 1, 0) FROM %s WHERE site_id = :site_id AND source_object_id = :target_id AND relation_kind = :kind', $linksTable),
						['site_id' => $siteId, 'target_id' => $targetId, 'kind' => $kind],
					);
					$this->connection->executeStatement(
						sprintf(
							'INSERT INTO %s (site_id, source_object_id, target_object_id, relation_kind, position, created_by, created_at) '.
							'VALUES (:site_id, :target_id, :source_id, :kind, :pos, :actor_id, NOW()) '.
							'ON CONFLICT (source_object_id, target_object_id, relation_kind) DO NOTHING',
							$linksTable,
						),
						[
							'site_id' => $siteId,
							'target_id' => $targetId,
							'source_id' => $sourceId,
							'kind' => $kind,
							'pos' => $mirrorPos,
							'actor_id' => $actorId,
						],
					);
				}
				$affectedTags[] = 'related_content.object.'.$targetId;
			} elseif (null !== $sourceTermId && null !== $targetTermId) {
				$rulesTable = $this->tableNames->resolve('related_term_rules');
				$this->connection->executeStatement(
					sprintf(
						'INSERT INTO %s (site_id, source_term_id, target_term_id, position, max_items, is_enabled, created_at, updated_at) '.
						'VALUES (:site_id, :source_term_id, :target_term_id, 0, 6, TRUE, NOW(), NOW()) '.
						'ON CONFLICT (site_id, source_term_id, target_term_id) DO NOTHING',
						$rulesTable,
					),
					[
						'site_id' => $siteId,
						'source_term_id' => $sourceTermId,
						'target_term_id' => $targetTermId,
					],
				);
			}

			$this->connection->executeStatement(
				sprintf('UPDATE %s SET state = \'approved\', decided_by = :actor_id, decided_at = NOW() WHERE id = :id AND site_id = :site_id', $table),
				['actor_id' => $actorId, 'id' => $suggestionId, 'site_id' => $siteId],
			);
		});

		if (null !== $targetId) {
			$this->cacheManager->bumpGeneration(RelatedContentLinkGenerationMarker::class);
		} else {
			$this->cacheManager->bumpGeneration(RelatedTermRuleGenerationMarker::class);
		}
		$this->renderedFragmentCache->invalidateTags(array_values(array_unique($affectedTags)));

		$this->auditRecorder->record(
			summary: sprintf('Approved related content suggestion #%d', $suggestionId),
			action: 'related_sugg_decided',
			objectType: 'related_suggestions',
			objectId: $suggestionId,
			details: ['suggestionId' => $suggestionId, 'decision' => 'approved'],
			siteId: $siteId,
		);

		$this->pipelineDispatcher?->dispatch(
			siteId: $siteId,
			triggerKey: RelatedContentPipelineProvider::TRIGGER_SUGGESTION_DECIDED,
			triggerPayload: [
				'site_id' => $siteId,
				'suggestion_id' => $suggestionId,
				'decision' => 'approved',
			],
		);

		return ['id' => $suggestionId, 'state' => 'approved'];
	}

	/**
	 * @return array{id: int, state: string}
	 */
	public function dismiss(int $siteId, int $suggestionId, ?User $actor = null): array
	{
		$table = $this->tableNames->resolve('related_suggestions');
		$updated = $this->connection->executeStatement(
			sprintf('UPDATE %s SET state = \'dismissed\', decided_by = :actor_id, decided_at = NOW() WHERE id = :id AND site_id = :site_id AND state = \'pending\'', $table),
			[
				'actor_id' => null !== $actor?->getId() ? (int) $actor->getId() : null,
				'id' => $suggestionId,
				'site_id' => $siteId,
			],
		);
		if (0 === $updated) {
			throw new \InvalidArgumentException('Pending suggestion not found.');
		}

		$this->auditRecorder->record(
			summary: sprintf('Dismissed related content suggestion #%d', $suggestionId),
			action: 'related_sugg_decided',
			objectType: 'related_suggestions',
			objectId: $suggestionId,
			details: ['suggestionId' => $suggestionId, 'decision' => 'dismissed'],
			siteId: $siteId,
		);

		$this->pipelineDispatcher?->dispatch(
			siteId: $siteId,
			triggerKey: RelatedContentPipelineProvider::TRIGGER_SUGGESTION_DECIDED,
			triggerPayload: [
				'site_id' => $siteId,
				'suggestion_id' => $suggestionId,
				'decision' => 'dismissed',
			],
		);

		return ['id' => $suggestionId, 'state' => 'dismissed'];
	}

	private function findWithoutSiteFilter(int $id): ?DbObject
	{
		return UnscopedDbObjectLoader::loadOne($this->entityManager, $id);
	}
}
