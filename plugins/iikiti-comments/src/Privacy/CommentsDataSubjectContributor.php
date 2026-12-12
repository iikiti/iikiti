<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Privacy;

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

final readonly class CommentsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-comments.comments';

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
		return 'iikiti-comments';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Comments & Notification Deliveries';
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
				categoryKey: 'comments',
				label: 'User Comments',
				description: 'Public and member comments, author names/emails/URLs, and notification deliveries.',
				defaultRetentionDays: 365,
				minRetentionDays: 30,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'consent',
				supportsHardDelete: false,
				legalHoldDefault: false,
			),
		];
	}

	#[\Override]
	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-comments');
		}

		$objectsTable = $this->tableNames->resolve('objects');
		[$where, $params] = $this->buildMatch($subject, $context->siteId);

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT id, site_id, comment_author_name, comment_author_email, comment_author_url, comment_body_text, created_date
				 FROM %s WHERE type = 'comment' AND %s ORDER BY id DESC LIMIT 2000",
				$objectsTable,
				$where,
			),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-comments',
			records: [] === $rows ? [] : ['comments' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-comments');
		}

		$objectsTable = $this->tableNames->resolve('objects');
		[$where, $params] = $this->buildMatch($subject, $context->siteId);

		$affected = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s
				 SET creator_id = NULL,
				     comment_author_name = 'Anonymous',
				     comment_author_email = NULL,
				     comment_author_url = NULL,
				     comment_ip_hash = NULL,
				     comment_spam_signals = NULL
				 WHERE type = 'comment' AND %s",
				$objectsTable,
				$where,
			),
			$params,
		);

		if ($subject->hasEmail()) {
			$notifTable = $this->tableNames->resolve('comment_notification_deliveries');
			$nWhere = 'LOWER(recipient) = :email';
			$nParams = ['email' => $subject->email];
			if ($context->siteId > 0) {
				$nWhere .= ' AND site_id = :siteId';
				$nParams['siteId'] = $context->siteId;
			}
			$affected += (int) $this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE %s', $notifTable, $nWhere),
				$nParams,
			);
		}

		return 0 === $affected ?
			DataSubjectErasureResult::noData(self::KEY, 'iikiti-comments') :
			new DataSubjectErasureResult(self::KEY, 'iikiti-comments', DataSubjectErasureOutcome::ANONYMIZED, $affected);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('comments' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-comments', $categoryKey, 0, 0, $dryRun);
		}

		$objectsTable = $this->tableNames->resolve('objects');
		$where = "type = 'comment' AND comment_deleted_at IS NOT NULL AND comment_deleted_at < :cutoff AND comment_author_email IS NOT NULL";
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $objectsTable, $where), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-comments', $categoryKey, 0, $count, true);
		}

		$anonymized = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s SET comment_author_name = 'Anonymous', comment_author_email = NULL, comment_author_url = NULL, comment_ip_hash = NULL WHERE %s",
				$objectsTable,
				$where,
			),
			$params,
		);

		return new RetentionPruneResult(self::KEY, 'iikiti-comments', $categoryKey, 0, $anonymized, false);
	}

	/**
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function buildMatch(DataSubjectIdentifier $subject, int $siteId): array
	{
		$or = [];
		$params = [];
		if ($subject->hasUserId()) {
			$or[] = 'creator_id = :uid';
			$params['uid'] = $subject->userId;
		}
		if ($subject->hasEmail()) {
			$or[] = 'LOWER(comment_author_email) = :email';
			$params['email'] = $subject->email;
		}
		$where = '('.implode(' OR ', $or).')';
		if ($siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		return [$where, $params];
	}
}
