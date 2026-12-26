<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidate;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidateRankerInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedItemsProviderInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedQuery;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Contributes `goes_with` candidates from category complement rules
 * (e.g. `Bikes` -> `Helmets`, `Protective Gear`).
 *
 * Uses a single batched window-function SQL query across all matching target terms
 * and a single ranker pass over the combined pool before slicing per rule and
 * round-robin interleaving. Enforces DAM grant/public/non-expired visibility in SQL.
 */
final readonly class TermComplementRulesProvider implements RelatedItemsProviderInterface
{
	/** @var list<RelatedCandidateRankerInterface> */
	private array $rankers;

	/**
	 * @param iterable<RelatedCandidateRankerInterface> $rankers
	 */
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		#[AutowireIterator('iikiti.related_content.ranker')]
		iterable $rankers = [],
	) {
		$this->rankers = is_array($rankers) ? array_values($rankers) : iterator_to_array($rankers, false);
	}

	#[\Override]
	public function getKey(): string
	{
		return 'rule';
	}

	#[\Override]
	public function getRelationKinds(): array
	{
		return [RelationKind::GoesWith];
	}

	#[\Override]
	public function getPriority(): int
	{
		return 40;
	}

	#[\Override]
	public function findCandidates(RelatedQuery $query): array
	{
		if ([] === $query->allowedTypes) {
			return [];
		}

		$rulesTable = $this->tableNames->resolve('related_term_rules');
		$termsTable = $this->tableNames->resolve('object_taxonomy_terms');
		$lookupTable = $this->tableNames->resolve('object_lookup');
		$grantsTable = $this->tableNames->resolve('digital_asset_site_grants');

		$rules = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT r.target_term_id, r.max_items, r.position '.
				'FROM %s r '.
				'INNER JOIN %s src_term ON src_term.term_id = r.source_term_id '.
				'WHERE r.site_id = :site_id AND r.is_enabled = TRUE AND src_term.object_id = :source_id '.
				'ORDER BY r.position ASC, r.id ASC',
				$rulesTable,
				$termsTable,
			),
			[
				'site_id' => $query->siteId,
				'source_id' => $query->sourceObjectId,
			],
		);
		if ([] === $rules) {
			return [];
		}

		$targetTermIds = [];
		$maxByTerm = [];
		foreach ($rules as $rule) {
			$tid = (int) ($rule['target_term_id'] ?? 0);
			if ($tid <= 0) {
				continue;
			}
			$maxItems = max(1, min(12, (int) ($rule['max_items'] ?? 6)));
			if (!isset($maxByTerm[$tid])) {
				$targetTermIds[] = $tid;
				$maxByTerm[$tid] = $maxItems;
			} else {
				$maxByTerm[$tid] = max($maxByTerm[$tid], $maxItems);
			}
		}
		if ([] === $targetTermIds) {
			return [];
		}

		$maxPoolLimit = ([] !== $maxByTerm ? max($maxByTerm) : 6) * 3;
		$nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				"WITH ranked AS (".
				"  SELECT ot.term_id, o.id, lower(o.type) AS type, ".
				"  ROW_NUMBER() OVER (PARTITION BY ot.term_id ORDER BY o.created_date DESC, o.id DESC) AS rn ".
				"  FROM %s ot ".
				"  INNER JOIN %s o ON o.id = ot.object_id ".
				"  WHERE ot.term_id IN (:term_ids) ".
				"  AND o.id <> :source_id ".
				"  AND lower(o.type) IN (:allowed_types) ".
				"  AND (CASE WHEN lower(o.type) IN ('uploadeddigitalasset', 'externaldigitalasset') THEN ".
				"    EXISTS (SELECT 1 FROM %s g WHERE g.asset_id = o.id AND g.site_id = :site_id) ".
				"    AND o.asset_visibility = 'public' ".
				"    AND NOT (o.asset_expires_at IS NOT NULL AND o.asset_expires_at <= :asset_now AND o.asset_expiry_action = 'make_private') ".
				"  ELSE o.site_id = :site_id END) ".
				") ".
				"SELECT term_id, id, type FROM ranked WHERE rn <= :pool_limit ORDER BY term_id, rn",
				$termsTable,
				$lookupTable,
				$grantsTable,
			),
			[
				'term_ids' => $targetTermIds,
				'source_id' => $query->sourceObjectId,
				'allowed_types' => $query->allowedTypes,
				'site_id' => $query->siteId,
				'asset_now' => $nowUtc,
				'pool_limit' => $maxPoolLimit,
			],
			[
				'term_ids' => ArrayParameterType::INTEGER,
				'allowed_types' => ArrayParameterType::STRING,
			],
		);

		$termIdsByObjectId = [];
		$uniqueCandidates = [];
		foreach ($rows as $row) {
			$tid = (int) ($row['term_id'] ?? 0);
			$id = (int) ($row['id'] ?? 0);
			$type = (string) ($row['type'] ?? '');
			if ($tid <= 0 || $id <= 0 || '' === $type) {
				continue;
			}
			$termIdsByObjectId[$id][$tid] = true;
			if (!isset($uniqueCandidates[$id])) {
				$uniqueCandidates[$id] = new RelatedCandidate($id, $type, 'rule');
			}
		}

		$pooled = array_values($uniqueCandidates);
		foreach ($this->rankers as $ranker) {
			try {
				$pooled = $ranker->rank($query, $pooled);
			} catch (\Throwable) {
				// Fail open on optional ranker error; keep recency order.
			}
		}

		// Partition ranked pool back into per-rule buckets capped by each rule's max_items.
		$buckets = [];
		foreach ($targetTermIds as $tid) {
			$buckets[$tid] = [];
		}
		foreach ($pooled as $candidate) {
			$matchingTerms = $termIdsByObjectId[$candidate->objectId] ?? [];
			foreach (array_keys($matchingTerms) as $tid) {
				if (isset($buckets[$tid]) && count($buckets[$tid]) < $maxByTerm[$tid]) {
					$buckets[$tid][] = $candidate;
				}
			}
		}

		$pools = array_values($buckets);
		$interleaved = [];
		$seen = [];
		$maxLen = 0;
		foreach ($pools as $pool) {
			$maxLen = max($maxLen, count($pool));
		}
		for ($i = 0; $i < $maxLen; ++$i) {
			foreach ($pools as $pool) {
				if (!isset($pool[$i])) {
					continue;
				}
				$candidate = $pool[$i];
				if (isset($seen[$candidate->objectId])) {
					continue;
				}
				$seen[$candidate->objectId] = true;
				$interleaved[] = $candidate;
				if (count($interleaved) >= $query->limit) {
					return $interleaved;
				}
			}
		}

		return $interleaved;
	}
}
