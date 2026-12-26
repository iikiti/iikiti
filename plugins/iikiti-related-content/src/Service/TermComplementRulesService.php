<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\RelatedContent\Cache\RelatedTermRuleGenerationMarker;

final readonly class TermComplementRulesService
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private DatabaseCacheManager $cacheManager,
		private AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function listRules(int $siteId): array
	{
		if ($siteId <= 0) {
			return [];
		}
		$table = $this->tableNames->resolve('related_term_rules');

		return $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, source_term_id, target_term_id, position, max_items, is_enabled, created_at, updated_at FROM %s WHERE site_id = :site_id ORDER BY position ASC, id ASC', $table),
			['site_id' => $siteId],
		);
	}

	public function saveRule(
		int $siteId,
		int $sourceTermId,
		int $targetTermId,
		int $position = 0,
		int $maxItems = 6,
		bool $isEnabled = true,
		?User $actor = null,
	): int {
		if ($siteId <= 0 || $sourceTermId <= 0 || $targetTermId <= 0 || $sourceTermId === $targetTermId) {
			throw new \InvalidArgumentException('Invalid term rule parameters.');
		}

		// Validate both IDs are taxonomyterm objects belonging to this site or global scope (0).
		$lookupTable = $this->tableNames->resolve('object_lookup');
		$validTerms = $this->connection->fetchFirstColumn(
			sprintf(
				"SELECT id FROM %s WHERE id IN (:ids) AND lower(type) = 'taxonomyterm' AND site_id IN (:site_id, 0)",
				$lookupTable,
			),
			['ids' => [$sourceTermId, $targetTermId], 'site_id' => $siteId],
			['ids' => ArrayParameterType::INTEGER],
		);
		if (count($validTerms) !== 2) {
			throw new \InvalidArgumentException('Source and target terms must exist as taxonomy terms in this site.');
		}

		$boundedMax = max(1, min(12, $maxItems));
		$table = $this->tableNames->resolve('related_term_rules');

		$id = (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, source_term_id, target_term_id, position, max_items, is_enabled, created_at, updated_at) '.
				'VALUES (:site_id, :source_term_id, :target_term_id, :position, :max_items, :is_enabled, NOW(), NOW()) '.
				'ON CONFLICT (site_id, source_term_id, target_term_id) DO UPDATE SET '.
				'position = EXCLUDED.position, max_items = EXCLUDED.max_items, is_enabled = EXCLUDED.is_enabled, updated_at = NOW() '.
				'RETURNING id',
				$table,
			),
			[
				'site_id' => $siteId,
				'source_term_id' => $sourceTermId,
				'target_term_id' => $targetTermId,
				'position' => $position,
				'max_items' => $boundedMax,
				'is_enabled' => $isEnabled,
			],
		);

		$this->cacheManager->bumpGeneration(RelatedTermRuleGenerationMarker::class);
		$this->auditRecorder->record(
			summary: sprintf('Saved category complement rule #%d (%d -> %d)', $id, $sourceTermId, $targetTermId),
			action: 'related_rule_saved',
			objectType: 'related_term_rules',
			objectId: $id,
			details: ['ruleId' => $id, 'sourceTermId' => $sourceTermId, 'targetTermId' => $targetTermId],
			siteId: $siteId,
		);

		return $id;
	}

	public function deleteRule(int $siteId, int $ruleId, ?User $actor = null): void
	{
		$table = $this->tableNames->resolve('related_term_rules');
		$deleted = $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE id = :id AND site_id = :site_id', $table),
			['id' => $ruleId, 'site_id' => $siteId],
		);
		if (0 === $deleted) {
			throw new \InvalidArgumentException('Term rule not found.');
		}

		$this->cacheManager->bumpGeneration(RelatedTermRuleGenerationMarker::class);
		$this->auditRecorder->record(
			summary: sprintf('Deleted category complement rule #%d', $ruleId),
			action: 'related_rule_deleted',
			objectType: 'related_term_rules',
			objectId: $ruleId,
			details: ['ruleId' => $ruleId],
			siteId: $siteId,
		);
	}
}
