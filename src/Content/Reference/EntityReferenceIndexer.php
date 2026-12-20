<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Repository\EntityReferenceRepository;

/**
 * Orchestrates indexing, target broken/restored marking, and full rebuilds
 * for the `entity_references` inverted dependency index.
 */
final class EntityReferenceIndexer
{
	public function __construct(
		private readonly EntityReferenceRepository $repository,
		private readonly ReferenceContributorRegistry $registry,
		private readonly PendingReferenceTriggerQueue $triggerQueue,
		private readonly EntityManagerInterface $entityManager,
		private readonly ?ProfilerTimer $profilerTimer = null,
		private readonly ?PublishedContentContext $publishedContentContext = null,
	) {
	}

	public function reindexSource(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): void
	{
		$normalizedType = EntityReferenceTypeAliases::normalize($sourceType);
		$contributors = $this->registry->getActiveContributors($normalizedType);
		if ([] === $contributors) {
			return;
		}

		$run = function () use ($contributors, $normalizedType, $sourceId, $siteId, $entity): void {
			foreach ($contributors as $contributor) {
				$extracted = $contributor->extractReferences($normalizedType, $sourceId, $siteId, $entity);
				$enriched = $this->resolveBrokenFlags($extracted, $siteId);
				$this->repository->replaceSourceReferences(
					$normalizedType,
					$sourceId,
					$contributor->getKey(),
					$siteId,
					$enriched,
				);
			}
		};

		if (null !== $this->publishedContentContext) {
			$this->publishedContentContext->runUnfiltered($run);
		} else {
			$run();
		}
	}

	public function deleteSource(string $sourceType, string $sourceId): void
	{
		$normalizedType = EntityReferenceTypeAliases::normalize($sourceType);
		$this->repository->deleteForSource($normalizedType, $sourceId);
	}

	public function markTargetBroken(
		string $targetType,
		string $targetId,
		int $siteId,
		string $reason,
		?string $targetKey = null,
		bool $allSites = false,
	): int {
		$normalizedType = EntityReferenceTypeAliases::normalize($targetType);
		$affected = $this->repository->markTargetBroken($normalizedType, $targetId, $siteId, $reason, $targetKey, $allSites);
		if ($affected > 0) {
			$this->triggerQueue->enqueue($siteId, $normalizedType, $targetId, $reason, $affected);
		}

		return $affected;
	}

	public function markTargetRestored(
		string $targetType,
		string $targetId,
		int $siteId,
		?string $targetKey = null,
		bool $allSites = false,
	): int {
		$normalizedType = EntityReferenceTypeAliases::normalize($targetType);

		return $this->repository->markTargetRestored($normalizedType, $targetId, $siteId, $targetKey, $allSites);
	}

	/**
	 * Rebuilds the `entity_references` index across all active contributors.
	 * Suppresses `core.references.broken_detected` triggers during rebuild.
	 *
	 * @param ?callable(int, string): void $onProgress
	 *
	 * @return array{sourcesProcessed: int, contributors: int}
	 */
	public function rebuildAll(?int $siteId = null, ?string $sourceType = null, ?callable $onProgress = null): array
	{
		$run = function () use ($siteId, $sourceType, $onProgress): array {
			$normalizedType = null !== $sourceType && '' !== $sourceType ?
				EntityReferenceTypeAliases::normalize($sourceType) :
				null;

			$contributors = $this->registry->getActiveContributors($normalizedType);
			$processed = 0;

			$this->triggerQueue->suppress(function () use ($contributors, $siteId, $normalizedType, $onProgress, &$processed): void {
				$startedAt = new \DateTimeImmutable('-1 second');
				$loop = function () use ($contributors, $siteId, $normalizedType, $onProgress, &$processed): void {
					foreach ($contributors as $contributor) {
						$sinceClear = 0;
						foreach ($contributor->iterateSourceIds($siteId) as $source) {
							$sType = EntityReferenceTypeAliases::normalize($source['sourceType']);
							if (null !== $normalizedType && $sType !== $normalizedType) {
								continue;
							}

							$extracted = $contributor->extractReferences($sType, $source['sourceId'], $source['siteId']);
							$enriched = $this->resolveBrokenFlags($extracted, $source['siteId']);
							$this->repository->replaceSourceReferences(
								$sType,
								$source['sourceId'],
								$contributor->getKey(),
								$source['siteId'],
								$enriched,
							);

							++$processed;
							++$sinceClear;
							if (null !== $onProgress) {
								$onProgress($processed, $sType);
							}

							if ($sinceClear >= 100) {
								$this->entityManager->clear();
								$sinceClear = 0;
							}
						}
					}
				};
				if (null !== $this->publishedContentContext) {
					$this->publishedContentContext->runUnfiltered($loop);
				} else {
					$loop();
				}

				// Prune only stale rows older than this rebuild so a mid-rebuild
				// failure never leaves entity_references wiped.
				$this->repository->deleteStaleForRebuild($startedAt, $siteId, $normalizedType);
			});

			return [
				'sourcesProcessed' => $processed,
				'contributors' => count($contributors),
			];
		};

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.references.rebuild', $run, 'content') :
			$run();
	}

	/**
	 * Batch-resolves targets to compute `isBroken` and `brokenReason` without N+1 queries.
	 *
	 * @param list<ExtractedReference> $extracted
	 *
	 * @return list<array{
	 *   targetType: string,
	 *   targetId: string,
	 *   targetKey: ?string,
	 *   relationType: string,
	 *   fieldPath: string,
	 *   isDraft: bool,
	 *   isBroken: bool,
	 *   brokenReason: ?string,
	 * }>
	 */
	private function resolveBrokenFlags(array $extracted, int $siteId): array
	{
		if ([] === $extracted) {
			return [];
		}

		$idsByType = [];
		foreach ($extracted as $edge) {
			$tType = EntityReferenceTypeAliases::normalize($edge->targetType);
			if ($edge->isBroken || 'internal_path' === $tType) {
				continue;
			}
			$idsByType[$tType][] = $edge->targetId;
		}

		$resolvedByType = [];
		foreach ($idsByType as $tType => $ids) {
			$resolvedByType[$tType] = $this->registry->resolveBatch($tType, array_values(array_unique($ids)), $siteId);
		}

		$edges = [];
		foreach ($extracted as $edge) {
			$row = $edge->toArray();
			if (!$row['isBroken'] && 'internal_path' !== $row['targetType']) {
				$tType = $row['targetType'];
				$hasResolver = [] !== $this->registry->getActiveResolvers($tType);
				if ($hasResolver) {
					$ref = $resolvedByType[$tType][$row['targetId']] ?? null;
					if (null === $ref || !$ref->exists) {
						$row['isBroken'] = true;
						$row['brokenReason'] = 'target_not_found';
					} elseif (!$ref->isLive) {
						$row['isBroken'] = true;
						$row['brokenReason'] = match ($ref->status) {
							'archived' => 'target_archived',
							'disabled', 'paused' => 'target_disabled',
							default => 'target_unpublished',
						};
					}
				}
			}
			$edges[] = $row;
		}

		return $edges;
	}
}
