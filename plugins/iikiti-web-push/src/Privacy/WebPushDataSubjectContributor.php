<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Privacy;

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
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;

final readonly class WebPushDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string CONTRIBUTOR_KEY = 'iikiti-web-push.subscriptions';
	public const string CATEGORY_SUBSCRIPTIONS = 'web_push.subscriptions';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public function getContributorKey(): string
	{
		return self::CONTRIBUTOR_KEY;
	}

	public function getPluginSlug(): string
	{
		return WebPushConsentDeclarationProvider::PLUGIN_SLUG;
	}

	public function getLabel(): string
	{
		return 'Web Push Subscriptions';
	}

	public function getExecutionPriority(): int
	{
		return 0;
	}

	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: self::CATEGORY_SUBSCRIPTIONS,
				label: 'Browser Push Subscriptions',
				description: 'Web Push subscription metadata, topic preferences, and delivery history linked to a user account.',
				defaultRetentionDays: 90,
				minRetentionDays: 7,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'consent',
			),
		];
	}

	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		if (null === $subject->userId) {
			return DataSubjectExportResult::empty(self::CONTRIBUTOR_KEY, WebPushConsentDeclarationProvider::PLUGIN_SLUG);
		}

		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$subTopicsTable = $this->tableNames->resolve('web_push_subscription_topics');
		$topicsTable = $this->tableNames->resolve('web_push_topics');

		$params = ['userId' => $subject->userId];
		$siteClause = '';
		if ($context->siteId > 0) {
			$siteClause = ' AND s.site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT s.id, s.site_id, s.locale, s.consent_categories, s.tags, s.user_agent_family, s.status, s.created_at, s.updated_at,
				        COALESCE(json_agg(t.slug) FILTER (WHERE t.slug IS NOT NULL), \'[]\'::json) AS topic_slugs
				 FROM %s s
				 LEFT JOIN %s st ON st.subscription_id = s.id
				 LEFT JOIN %s t ON t.id = st.topic_id
				 WHERE s.user_id = :userId%s
				 GROUP BY s.id
				 ORDER BY s.id ASC',
				$subsTable,
				$subTopicsTable,
				$topicsTable,
				$siteClause,
			),
			$params,
		);

		if ([] === $rows) {
			return DataSubjectExportResult::empty(self::CONTRIBUTOR_KEY, WebPushConsentDeclarationProvider::PLUGIN_SLUG);
		}

		$records = [];
		foreach ($rows as $row) {
			$decodedConsent = json_decode((string) $row['consent_categories'], true);
			$decodedTags = json_decode((string) $row['tags'], true);
			$decodedTopics = json_decode((string) $row['topic_slugs'], true);
			$records[] = [
				'id' => (int) $row['id'],
				'site_id' => (int) $row['site_id'],
				'locale' => $row['locale'],
				'consent_categories' => is_array($decodedConsent) ? $decodedConsent : [],
				'tags' => is_array($decodedTags) ? $decodedTags : [],
				'topics' => is_array($decodedTopics) ? $decodedTopics : [],
				'user_agent_family' => $row['user_agent_family'],
				'status' => $row['status'],
				'created_at' => $row['created_at'],
				'updated_at' => $row['updated_at'],
			];
		}

		return new DataSubjectExportResult(
			contributorKey: self::CONTRIBUTOR_KEY,
			pluginSlug: WebPushConsentDeclarationProvider::PLUGIN_SLUG,
			records: [self::CATEGORY_SUBSCRIPTIONS => $records],
			recordCount: count($records),
			notes: ['Cryptographic push endpoint URLs and encryption keys (p256dh/auth) are redacted from exports.'],
		);
	}

	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (null === $subject->userId) {
			return DataSubjectErasureResult::noData(self::CONTRIBUTOR_KEY, WebPushConsentDeclarationProvider::PLUGIN_SLUG);
		}

		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$subTopicsTable = $this->tableNames->resolve('web_push_subscription_topics');
		$deliveriesTable = $this->tableNames->resolve('web_push_deliveries');

		$params = ['userId' => $subject->userId];
		$siteClause = '';
		if ($context->siteId > 0) {
			$siteClause = ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$ids = $this->connection->fetchFirstColumn(
			sprintf('SELECT id FROM %s WHERE user_id = :userId%s', $subsTable, $siteClause),
			$params,
		);
		$subIds = array_map('intval', $ids);

		if ([] === $subIds) {
			return DataSubjectErasureResult::noData(self::CONTRIBUTOR_KEY, WebPushConsentDeclarationProvider::PLUGIN_SLUG);
		}

		// Delete topic memberships and wipe click tokens on deliveries while preserving aggregate campaign counters.
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE subscription_id IN (:ids)', $subTopicsTable),
			['ids' => $subIds],
			['ids' => ArrayParameterType::INTEGER],
		);
		$this->connection->executeStatement(
			sprintf('UPDATE %s SET click_token_hash = NULL, error_excerpt = NULL WHERE subscription_id IN (:ids)', $deliveriesTable),
			['ids' => $subIds],
			['ids' => ArrayParameterType::INTEGER],
		);
		$affected = $this->connection->executeStatement(
			sprintf(
				'UPDATE %s
				 SET status = \'revoked\',
				     user_id = NULL,
				     endpoint = \'\',
				     endpoint_hash = encode(sha256((\'revoked:\' || id::text || \':\' || random()::text)::bytea), \'hex\'),
				     p256dh = \'\',
				     auth_token_encrypted = \'\',
				     consent_proof_token = NULL,
				     consent_categories = \'[]\'::jsonb,
				     tags = \'[]\'::jsonb,
				     updated_at = NOW()
				 WHERE id IN (:ids)',
				$subsTable,
			),
			['ids' => $subIds],
			['ids' => ArrayParameterType::INTEGER],
		);

		return new DataSubjectErasureResult(
			contributorKey: self::CONTRIBUTOR_KEY,
			pluginSlug: WebPushConsentDeclarationProvider::PLUGIN_SLUG,
			outcome: DataSubjectErasureOutcome::ANONYMIZED,
			affectedCount: (int) $affected,
			details: ['subscriptions_revoked' => (int) $affected],
		);
	}

	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if (self::CATEGORY_SUBSCRIPTIONS !== $categoryKey) {
			return new RetentionPruneResult(self::CONTRIBUTOR_KEY, WebPushConsentDeclarationProvider::PLUGIN_SLUG, $categoryKey, dryRun: $dryRun);
		}

		$siteClause = null !== $siteId ? ' AND site_id = :siteId' : '';
		$params = ['cutoff' => $cutoff->format(\DateTimeInterface::ATOM)];
		if (null !== $siteId) {
			$params['siteId'] = $siteId;
		}

		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$deliveriesTable = $this->tableNames->resolve('web_push_deliveries');

		if ($dryRun) {
			$deliveries = (int) $this->connection->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s WHERE created_at < :cutoff', $deliveriesTable).$siteClause,
				$params,
			);
			$subs = (int) $this->connection->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s WHERE status IN (\'expired\', \'unsubscribed\', \'revoked\') AND updated_at < :cutoff', $subsTable).$siteClause,
				$params,
			);

			return new RetentionPruneResult(
				self::CONTRIBUTOR_KEY,
				WebPushConsentDeclarationProvider::PLUGIN_SLUG,
				$categoryKey,
				deletedCount: $deliveries + $subs,
				dryRun: true,
				details: ['deliveries' => $deliveries, 'subscriptions' => $subs],
			);
		}

		$deliveriesDeleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE created_at < :cutoff', $deliveriesTable).$siteClause,
			$params,
		);
		$subsDeleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE status IN (\'expired\', \'unsubscribed\', \'revoked\') AND updated_at < :cutoff', $subsTable).$siteClause,
			$params,
		);

		return new RetentionPruneResult(
			self::CONTRIBUTOR_KEY,
			WebPushConsentDeclarationProvider::PLUGIN_SLUG,
			$categoryKey,
			deletedCount: $deliveriesDeleted + $subsDeleted,
			dryRun: false,
			details: ['deliveries' => $deliveriesDeleted, 'subscriptions' => $subsDeleted],
		);
	}
}
