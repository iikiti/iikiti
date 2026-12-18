<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Privacy;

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
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;

final readonly class EditorialCommentsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-editorial-comments.comments';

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
		return EditorialCommentsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Internal Editorial Review Comments';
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
				categoryKey: 'editorial_comments',
				label: 'Editorial Review Comments',
				description: 'Internal editorial comment attribution and mention links.',
				defaultRetentionDays: 365,
				minRetentionDays: 30,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'legitimate_interest',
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
		if (!$subject->hasUserId()) {
			return DataSubjectExportResult::empty(self::KEY, EditorialCommentsBundle::PLUGIN_SLUG);
		}

		$commentsTable = $this->tableNames->resolve('editorial_comments');
		$mentionsTable = $this->tableNames->resolve('editorial_comment_mentions');
		$params = ['uid' => $subject->userId];
		$siteClause = '';
		if ($context->siteId > 0) {
			$siteClause = ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$comments = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, thread_id, author_display_name, body, created_at FROM %s WHERE author_user_id = :uid%s ORDER BY id DESC LIMIT 1000', $commentsTable, $siteClause),
			$params,
		);
		$mentions = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, thread_id, comment_id, notified_at, created_at FROM %s WHERE mentioned_user_id = :uid%s ORDER BY id DESC LIMIT 1000', $mentionsTable, $siteClause),
			$params,
		);

		$records = [];
		if ([] !== $comments) {
			$records['editorial_comments'] = $comments;
		}
		if ([] !== $mentions) {
			$records['editorial_comment_mentions'] = $mentions;
		}

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EditorialCommentsBundle::PLUGIN_SLUG,
			records: $records,
			recordCount: \count($comments) + \count($mentions),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId()) {
			return DataSubjectErasureResult::noData(self::KEY, EditorialCommentsBundle::PLUGIN_SLUG);
		}

		$commentsTable = $this->tableNames->resolve('editorial_comments');
		$threadsTable = $this->tableNames->resolve('editorial_comment_threads');
		$mentionsTable = $this->tableNames->resolve('editorial_comment_mentions');
		$params = ['uid' => $subject->userId];
		$siteClause = '';
		if ($context->siteId > 0) {
			$siteClause = ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$affected = (int) $this->connection->executeStatement(
			sprintf("UPDATE %s SET author_user_id = NULL, author_display_name = 'Deleted user' WHERE author_user_id = :uid%s", $commentsTable, $siteClause),
			$params,
		);
		$affected += (int) $this->connection->executeStatement(
			sprintf('UPDATE %s SET created_by_user_id = NULL WHERE created_by_user_id = :uid%s', $threadsTable, $siteClause),
			$params,
		);
		$affected += (int) $this->connection->executeStatement(
			sprintf('UPDATE %s SET resolved_by_user_id = NULL WHERE resolved_by_user_id = :uid%s', $threadsTable, $siteClause),
			$params,
		);
		$affected += (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE mentioned_user_id = :uid%s', $mentionsTable, $siteClause),
			$params,
		);
		$affected += (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s
				 SET mentioned_user_ids = COALESCE(
				     (SELECT jsonb_agg(elem) FROM jsonb_array_elements(mentioned_user_ids) AS elem WHERE elem <> to_jsonb(CAST(:uid AS bigint))),
				     '[]'::jsonb
				 )
				 WHERE mentioned_user_ids @> jsonb_build_array(CAST(:uid AS bigint))%s",
				$commentsTable,
				$siteClause,
			),
			$params,
		);

		return 0 === $affected ?
			DataSubjectErasureResult::noData(self::KEY, EditorialCommentsBundle::PLUGIN_SLUG) :
			new DataSubjectErasureResult(self::KEY, EditorialCommentsBundle::PLUGIN_SLUG, DataSubjectErasureOutcome::ANONYMIZED, $affected);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('editorial_comments' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, EditorialCommentsBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
		}

		$commentsTable = $this->tableNames->resolve('editorial_comments');
		$where = "deleted_at IS NOT NULL AND deleted_at < :cutoff AND (author_user_id IS NOT NULL OR author_display_name <> 'Deleted user')";
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $commentsTable, $where), $params);

			return new RetentionPruneResult(self::KEY, EditorialCommentsBundle::PLUGIN_SLUG, $categoryKey, 0, $count, true);
		}

		$anonymized = (int) $this->connection->executeStatement(
			sprintf("UPDATE %s SET author_user_id = NULL, author_display_name = 'Deleted user' WHERE %s", $commentsTable, $where),
			$params,
		);

		return new RetentionPruneResult(self::KEY, EditorialCommentsBundle::PLUGIN_SLUG, $categoryKey, 0, $anonymized, false);
	}
}
