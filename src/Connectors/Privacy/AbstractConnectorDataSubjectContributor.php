<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureOutcome;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\RetentionAction;
use iikiti\CMS\Privacy\RetentionPruneResult;

/**
 * Shared DSAR contributor base for CRM and Accounting connector plugins that store
 * external-ID mappings in `connector_entity_links`. Strictly scopes user/email
 * lookups to `local_entity_type IN ('contact', 'customer', 'user')` to prevent
 * cross-customer order-ID collisions.
 */
abstract readonly class AbstractConnectorDataSubjectContributor implements DataSubjectContributorInterface
{
	private const SUBJECT_ENTITY_TYPES = ['contact', 'customer', 'user'];

	public function __construct(
		protected Connection $connection,
		protected DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 10;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: $this->getPluginSlug().'_links',
				label: $this->getLabel().' Entity Links',
				description: 'External ID mappings linking local users, leads, or orders to external CRM/accounting records.',
				defaultRetentionDays: 365,
				minRetentionDays: 30,
				maxRetentionDays: 2555,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'contract',
				supportsHardDelete: true,
				legalHoldDefault: false,
			),
		];
	}

	#[\Override]
	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		$table = $this->tableNames->resolve('connector_entity_links');
		$rows = [];

		$ids = $this->collectSubjectLocalIds($subject);
		if ([] !== $ids) {
			$rows = array_merge($rows, $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT id, site_id, connector_key, local_entity_type, local_entity_id, external_entity_type, external_entity_id, sync_state, last_synced_at
					 FROM %s WHERE plugin_slug = :plugin AND site_id = :siteId AND local_entity_type IN (:types) AND local_entity_id IN (:ids)
					 ORDER BY id DESC LIMIT 500',
					$table,
				),
				['plugin' => $this->getPluginSlug(), 'siteId' => $context->siteId, 'types' => self::SUBJECT_ENTITY_TYPES, 'ids' => $ids],
				['types' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::STRING],
			));
		}

		foreach ($this->resolveAdditionalEntityMatches($subject, $context->siteId) as $match) {
			if ([] === $match['ids']) {
				continue;
			}
			$rows = array_merge($rows, $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT id, site_id, connector_key, local_entity_type, local_entity_id, external_entity_type, external_entity_id, sync_state, last_synced_at
					 FROM %s WHERE plugin_slug = :plugin AND site_id = :siteId AND local_entity_type = :type AND local_entity_id IN (:ids)
					 ORDER BY id DESC LIMIT 500',
					$table,
				),
				['plugin' => $this->getPluginSlug(), 'siteId' => $context->siteId, 'type' => $match['type'], 'ids' => $match['ids']],
				['ids' => ArrayParameterType::STRING],
			));
		}

		if ([] === $rows) {
			return DataSubjectExportResult::empty($this->getContributorKey(), $this->getPluginSlug());
		}

		return new DataSubjectExportResult(
			contributorKey: $this->getContributorKey(),
			pluginSlug: $this->getPluginSlug(),
			records: [$this->getPluginSlug().'_links' => $rows],
			recordCount: count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		$table = $this->tableNames->resolve('connector_entity_links');
		$deleted = 0;

		$ids = $this->collectSubjectLocalIds($subject);
		if ([] !== $ids) {
			$deleted += (int) $this->connection->executeStatement(
				sprintf(
					'DELETE FROM %s WHERE plugin_slug = :plugin AND site_id = :siteId AND local_entity_type IN (:types) AND local_entity_id IN (:ids)',
					$table,
				),
				['plugin' => $this->getPluginSlug(), 'siteId' => $context->siteId, 'types' => self::SUBJECT_ENTITY_TYPES, 'ids' => $ids],
				['types' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::STRING],
			);
		}

		foreach ($this->resolveAdditionalEntityMatches($subject, $context->siteId) as $match) {
			if ([] === $match['ids']) {
				continue;
			}
			$deleted += (int) $this->connection->executeStatement(
				sprintf(
					'DELETE FROM %s WHERE plugin_slug = :plugin AND site_id = :siteId AND local_entity_type = :type AND local_entity_id IN (:ids)',
					$table,
				),
				['plugin' => $this->getPluginSlug(), 'siteId' => $context->siteId, 'type' => $match['type'], 'ids' => $match['ids']],
				['ids' => ArrayParameterType::STRING],
			);
		}

		return new DataSubjectErasureResult(
			contributorKey: $this->getContributorKey(),
			pluginSlug: $this->getPluginSlug(),
			outcome: $deleted > 0 ? DataSubjectErasureOutcome::ERASED : DataSubjectErasureOutcome::NO_DATA,
			affectedCount: $deleted,
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		$table = $this->tableNames->resolve('connector_entity_links');
		$params = ['plugin' => $this->getPluginSlug(), 'cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		$siteClause = '';
		if (null !== $siteId) {
			$siteClause = ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s WHERE plugin_slug = :plugin AND last_synced_at < :cutoff%s', $table, $siteClause),
				$params,
			);

			return new RetentionPruneResult($this->getContributorKey(), $this->getPluginSlug(), $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE plugin_slug = :plugin AND last_synced_at < :cutoff%s', $table, $siteClause),
			$params,
		);

		return new RetentionPruneResult($this->getContributorKey(), $this->getPluginSlug(), $categoryKey, $deleted, 0, false);
	}

	/**
	 * Override in accounting contributors to resolve subject-owned order IDs for `local_entity_type = 'order'`.
	 *
	 * @return list<array{type: string, ids: list<string>}>
	 */
	protected function resolveAdditionalEntityMatches(DataSubjectIdentifier $subject, int $siteId): array
	{
		return [];
	}

	/** @return list<string> */
	private function collectSubjectLocalIds(DataSubjectIdentifier $subject): array
	{
		$ids = [];
		if ($subject->hasUserId() && null !== $subject->userId) {
			$ids[] = (string) $subject->userId;
		}
		if ($subject->hasEmail() && null !== $subject->email) {
			$ids[] = strtolower(trim($subject->email));
		}

		return array_values(array_unique($ids));
	}
}
