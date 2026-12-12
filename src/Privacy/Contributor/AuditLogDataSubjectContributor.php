<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy\Contributor;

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
 * Core data subject contributor for {@see \iikiti\CMS\Entity\AuditLogEntry}.
 *
 * Runs last (priority -200) so any audit entries emitted during DSAR erasure
 * are also pseudonymized while preserving immutable compliance proof integrity
 * (GDPR Art. 17(3)(b)/(e)).
 */
final readonly class AuditLogDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'core.audit_log';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getContributorKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'core';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Core Audit Log Entries';
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return -200;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'audit_logs',
				label: 'Security & Administrative Audit Logs',
				description: 'Append-only audit history of user actions, IP addresses, and user agents.',
				defaultRetentionDays: 730,
				minRetentionDays: 30,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'legal_obligation',
				supportsHardDelete: false,
				legalHoldDefault: true,
			),
		];
	}

	#[\Override]
	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		if (!$subject->hasUserId()) {
			return DataSubjectExportResult::empty(self::KEY, 'core');
		}

		$table = $this->tableNames->resolve('audit_log_entries');
		$where = 'user_id = :uid';
		$params = ['uid' => $subject->userId];
		if ($context->siteId > 0) {
			$where .= ' AND site_id = :sid';
			$params['sid'] = $context->siteId;
		}

		$limit = max(1, min(10_000, $context->maxRecordsPerCategory));
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, action, object_type, object_id, site_id, summary, ip_address, user_agent, request_uri, created_at
				 FROM %s WHERE %s ORDER BY id DESC LIMIT %d',
				$table,
				$where,
				$limit,
			),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'core',
			records: [] === $rows ? [] : ['audit_log_entries' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId()) {
			return DataSubjectErasureResult::noData(self::KEY, 'core');
		}

		$userId = (int) $subject->userId;
		$table = $this->tableNames->resolve('audit_log_entries');
		$placeholder = sprintf('[erased-user-%d]', $userId);

		$siteClause = $context->siteId > 0 ? ' AND site_id = :sid' : '';
		$params = ['uid' => $userId, 'placeholder' => $placeholder];
		if ($context->siteId > 0) {
			$params['sid'] = $context->siteId;
		}

		// 1. Pseudonymize actor columns on rows initiated by this user.
		$actorAffected = (int) $this->connection->executeStatement(
			sprintf(
				'UPDATE %s
				 SET user_id = NULL, username_snapshot = :placeholder, ip_address = NULL, user_agent = NULL
				 WHERE user_id = :uid%s',
				$table,
				$siteClause,
			),
			$params,
		);

		// 2. Scrub PII snapshots/summaries on rows targeting this User object (e.g. user_deactivated).
		$targetAffected = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s
				 SET summary = CONCAT(action, ' on ', CAST(:placeholder AS TEXT)),
				     before_state = NULL,
				     after_state = NULL,
				     context = '{}'::json
				 WHERE LOWER(object_type) = 'user' AND object_id = :uid%s",
				$table,
				$siteClause,
			),
			$params,
		);

		$total = $actorAffected + $targetAffected;
		if (0 === $total) {
			return DataSubjectErasureResult::noData(self::KEY, 'core');
		}

		return new DataSubjectErasureResult(
			contributorKey: self::KEY,
			pluginSlug: 'core',
			outcome: DataSubjectErasureOutcome::RETAINED_LEGAL_HOLD,
			affectedCount: $total,
			retainedCount: $total,
			legalHoldReason: 'Audit log entries retained for security and compliance proof (GDPR Art. 17(3)(b)/(e)) with actor PII pseudonymized.',
			details: [
				'actor_rows_pseudonymized' => $actorAffected,
				'target_user_rows_scrubbed' => $targetAffected,
			],
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('audit_logs' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'core', $categoryKey, 0, 0, $dryRun);
		}

		$table = $this->tableNames->resolve('audit_log_entries');
		$where = "created_at < :cutoff AND action NOT IN ('dsar_request_completed', 'dsar_request_approved')";
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :sid';
			$params['sid'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);

			return new RetentionPruneResult(self::KEY, 'core', $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);

		return new RetentionPruneResult(self::KEY, 'core', $categoryKey, $deleted, 0, false);
	}
}
