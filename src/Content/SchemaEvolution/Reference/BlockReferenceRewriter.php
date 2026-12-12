<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution\Reference;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\ContentTargetLock;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetProviderInterface;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Content\SchemaEvolution\FieldMigrationOperation;
use iikiti\CMS\Content\SchemaEvolution\QueryBlockReferenceScanner;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\SiteAccessPolicy;

/**
 * Revision-aware rewriter for `query` block references targeting `ct_<slug>`
 * on field `rename` and `drop` operations.
 */
final readonly class BlockReferenceRewriter
{
	public function __construct(
		private QueryBlockReferenceScanner $scanner,
		private RevisionTargetRegistry $targets,
		private ContentTargetLock $lock,
		private RevisionRecorder $recorder,
		private EntityManagerInterface $entityManager,
		private SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	/**
	 * @param list<FieldMigrationOperation> $operations
	 *
	 * @return array{rewritten: int, skipped: int, details: list<array<string, mixed>>}
	 */
	public function rewrite(
		ContentTypeDefinition $ct,
		array $operations,
		string $mode,
		?User $actor,
		int $runId,
	): array {
		if (SchemaReferenceRewriterInterface::MODE_NONE === $mode) {
			return ['rewritten' => 0, 'skipped' => 0, 'details' => []];
		}

		$renames = [];
		$drops = [];
		foreach ($operations as $op) {
			if (FieldMigrationOperation::TYPE_RENAME === $op->type && null !== $op->to) {
				$renames[$op->field] = $op->to;
			} elseif (FieldMigrationOperation::TYPE_DROP === $op->type) {
				$drops[$op->field] = true;
			}
		}
		if ([] === $renames && [] === $drops) {
			return ['rewritten' => 0, 'skipped' => 0, 'details' => []];
		}

		$scan = $this->scanner->scan($ct, array_values(array_unique(array_merge(array_keys($renames), array_keys($drops)))));
		$uniqueTargets = [];
		foreach ($scan['references'] as $ref) {
			$key = ((string) $ref['contextType']).':'.((int) $ref['contextId']);
			$uniqueTargets[$key] = [
				'contextType' => (string) $ref['contextType'],
				'contextId' => (int) $ref['contextId'],
			];
		}

		$logicalType = $ct->getLogicalObjectType();
		$includePublished = SchemaReferenceRewriterInterface::MODE_DRAFT_AND_PUBLISHED === $mode;
		$rewritten = 0;
		$skipped = 0;
		$details = [];

		foreach ($uniqueTargets as $targetInfo) {
			$targetType = 'template' === $targetInfo['contextType'] ? 'template' : 'object';
			$targetId = $targetInfo['contextId'];
			$provider = $this->targets->get($targetType);
			if (null === $provider) {
				++$skipped;
				continue;
			}

			$outcome = $this->lock->run($targetType, $targetId, function (RevisionTargetProviderInterface $prov, DbObject $target, \DateTimeImmutable $now) use (
				$actor,
				$ct,
				$logicalType,
				$renames,
				$drops,
				$includePublished,
				$runId,
			): array {
				$targetSiteId = (int) $target->getSiteId();
				$ctSiteId = (int) $ct->getSiteId();
				if (null !== $actor) {
					if (0 === $targetSiteId && !$this->siteAccessPolicy->isGlobalAdmin($actor)) {
						return ['status' => 'skipped', 'reason' => 'unauthorized_global_target'];
					}
					if ($ctSiteId > 0 && $targetSiteId > 0 && $targetSiteId !== $ctSiteId) {
						return ['status' => 'skipped', 'reason' => 'cross_site_target'];
					}
					if (!$prov->authorize($actor, $target, 'write')) {
						return ['status' => 'skipped', 'reason' => 'unauthorized'];
					}
					if ($includePublished && !$prov->authorize($actor, $target, 'publish')) {
						return ['status' => 'skipped', 'reason' => 'unauthorized_publish'];
					}
				}

				$draftChanged = false;
				$liveChanged = false;
				$draftProp = $target instanceof Template ? 'blocks_draft' : 'dynamic_blocks_draft';
				$liveProp = $target instanceof Template ? 'blocks' : 'dynamic_blocks';

				$draftVal = $target->getProperties()->get($draftProp)?->getValue();
				if (is_array($draftVal)) {
					$updatedDraft = $this->rewriteTreeMap($draftVal, $logicalType, $renames, $drops, $draftChanged);
					if ($draftChanged) {
						$target->setProperty($draftProp, $updatedDraft);
					}
				}

				if ($includePublished) {
					$liveVal = $target->getProperties()->get($liveProp)?->getValue();
					if (is_array($liveVal)) {
						$updatedLive = $this->rewriteTreeMap($liveVal, $logicalType, $renames, $drops, $liveChanged);
						if ($liveChanged) {
							$target->setProperty($liveProp, $updatedLive);
						}
					}
				}

				if (!$draftChanged && !$liveChanged) {
					return ['status' => 'unchanged'];
				}

				$rev = null;
				if ($draftChanged) {
					$draftSnapshot = $prov->snapshot($target, RevisionState::Draft);
					$rev = $this->recorder->record(
						type: $prov->type(),
						target: $target,
						kind: RevisionKind::Replace,
						state: RevisionState::Draft,
						snapshot: $draftSnapshot,
						now: $now,
						authorId: $actor?->getId(),
						note: sprintf('Auto-rewritten by schema migration #%d', $runId),
						metadata: ['schema_migration_run_id' => $runId],
					);
				}
				if ($liveChanged) {
					$liveSnapshot = $prov->snapshot($target, RevisionState::Published);
					$rev = $this->recorder->record(
						type: $prov->type(),
						target: $target,
						kind: RevisionKind::Replace,
						state: RevisionState::Published,
						snapshot: $liveSnapshot,
						now: $now,
						authorId: $actor?->getId(),
						note: sprintf('Auto-rewritten by schema migration #%d', $runId),
						metadata: ['schema_migration_run_id' => $runId],
					);
				}

				// Flush AFTER record() so ContentRevision IDENTITY $id is populated.
				$this->entityManager->flush();

				return ['status' => 'rewritten', 'revisionId' => null !== $rev ? (int) $rev->getId() : null];
			});

			if ('rewritten' === ($outcome['status'] ?? null)) {
				++$rewritten;
				$details[] = [
					'contextType' => $targetInfo['contextType'],
					'contextId' => $targetId,
					'revisionId' => $outcome['revisionId'],
				];
			} elseif ('skipped' === ($outcome['status'] ?? null)) {
				++$skipped;
				$details[] = [
					'contextType' => $targetInfo['contextType'],
					'contextId' => $targetId,
					'skipped' => true,
					'reason' => $outcome['reason'],
				];
			}
		}

		return [
			'rewritten' => $rewritten,
			'skipped' => $skipped,
			'details' => $details,
		];
	}

	/**
	 * @param array<int|string, mixed> $treeMap
	 * @param array<string, string>    $renames
	 * @param array<string, true>      $drops
	 *
	 * @return array<int|string, mixed>
	 */
	private function rewriteTreeMap(array $treeMap, string $logicalType, array $renames, array $drops, bool &$changed = false): array
	{
		$changed = false;
		foreach ($treeMap as $slot => $nodes) {
			if (!is_array($nodes)) {
				continue;
			}
			$wasList = array_is_list($nodes);
			$nodeList = $wasList ? $nodes : [$nodes];
			$slotChanged = false;
			$rewritten = $this->rewriteNodeList($nodeList, $logicalType, $renames, $drops, $slotChanged);
			if ($slotChanged) {
				$treeMap[$slot] = $wasList ? $rewritten : $rewritten[0];
				$changed = true;
			}
		}

		return $treeMap;
	}

	/**
	 * @param array<int|string, mixed> $nodes
	 * @param array<string, string>    $renames
	 * @param array<string, true>      $drops
	 *
	 * @return array<int|string, mixed>
	 */
	private function rewriteNodeList(array $nodes, string $logicalType, array $renames, array $drops, bool &$changed = false): array
	{
		$changed = false;
		foreach ($nodes as $idx => $node) {
			if (!is_array($node)) {
				continue;
			}
			if ('query' === strtolower((string) ($node['type'] ?? ''))) {
				$content = $node['content'] ?? null;
				$wasJsonString = is_string($content);
				if ($wasJsonString) {
					$content = json_decode($content, true);
				}
				if (is_array($content) && ($content['objectType'] ?? null) === $logicalType) {
					$nodeChanged = false;
					$content = $this->rewriteQueryContent($content, $renames, $drops, $nodeChanged);
					if ($nodeChanged) {
						$node['content'] = $wasJsonString ? json_encode($content, JSON_THROW_ON_ERROR) : $content;
						$changed = true;
					}
					if (is_array($node['children'] ?? null)) {
						$bindChanged = false;
						$node['children'] = $this->rewriteBindingsRecursive($node['children'], $renames, $drops, $bindChanged);
						if ($bindChanged) {
							$changed = true;
						}
					}
					$nodes[$idx] = $node;
					continue;
				}
			}
			if (is_array($node['children'] ?? null)) {
				$childChanged = false;
				$node['children'] = $this->rewriteNodeList($node['children'], $logicalType, $renames, $drops, $childChanged);
				if ($childChanged) {
					$changed = true;
				}
				$nodes[$idx] = $node;
			}
		}

		return $nodes;
	}

	/**
	 * @param array<string, mixed>  $content
	 * @param array<string, string> $renames
	 * @param array<string, true>   $drops
	 *
	 * @return array<string, mixed>
	 */
	private function rewriteQueryContent(array $content, array $renames, array $drops, bool &$changed): array
	{
		foreach (['filters', 'orderBy'] as $listKey) {
			if (!is_array($content[$listKey] ?? null)) {
				continue;
			}
			$out = [];
			foreach ($content[$listKey] as $item) {
				if (!is_array($item) || !is_string($item['field'] ?? null)) {
					$out[] = $item;
					continue;
				}
				$wasDropped = false;
				$rewritten = $this->rewriteFieldRef($item['field'], $renames, $drops, $wasDropped);
				if ($wasDropped) {
					$changed = true;
					continue;
				}
				if ($rewritten !== $item['field']) {
					$item['field'] = $rewritten;
					$changed = true;
				}
				$out[] = $item;
			}
			$content[$listKey] = $out;
		}

		return $content;
	}

	/**
	 * @param array<string, string> $renames
	 * @param array<string, true>   $drops
	 */
	private function rewriteBindingsRecursive(mixed $value, array $renames, array $drops, bool &$changed = false): mixed
	{
		if (is_string($value)) {
			if (1 === preg_match('/^(properties|property)\.([a-z][a-z0-9_]{0,63})$/', $value, $m)) {
				$prefix = $m[1];
				$field = $m[2];
				if (isset($drops[$field])) {
					$changed = true;

					return '';
				}
				if (isset($renames[$field])) {
					$changed = true;

					return $prefix.'.'.$renames[$field];
				}
			}

			return $value;
		}

		if (is_array($value)) {
			// Do not rewrite bindings inside a nested query block targeting a different content type.
			if ('query' === strtolower((string) ($value['type'] ?? ''))) {
				return $value;
			}
			foreach ($value as $k => $v) {
				$subChanged = false;
				$value[$k] = $this->rewriteBindingsRecursive($v, $renames, $drops, $subChanged);
				if ($subChanged) {
					$changed = true;
				}
			}
		}

		return $value;
	}

	/**
	 * @param array<string, string> $renames
	 * @param array<string, true>   $drops
	 */
	private function rewriteFieldRef(string $ref, array $renames, array $drops, bool &$wasDropped = false): string
	{
		$wasDropped = false;
		if (1 === preg_match('/^(properties|property)\.([a-z][a-z0-9_]{0,63})$/', $ref, $m)) {
			$prefix = $m[1];
			$field = $m[2];
			if (isset($drops[$field])) {
				$wasDropped = true;

				return '';
			}

			return isset($renames[$field]) ? $prefix.'.'.$renames[$field] : $ref;
		}
		if (isset($drops[$ref])) {
			$wasDropped = true;

			return '';
		}

		return $renames[$ref] ?? $ref;
	}
}
