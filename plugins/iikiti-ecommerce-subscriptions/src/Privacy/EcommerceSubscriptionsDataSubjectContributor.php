<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Privacy;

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

final readonly class EcommerceSubscriptionsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-subscriptions.subscriptions';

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
		return 'iikiti-ecommerce-subscriptions';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Subscriptions & Usage';
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 20;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'subscription_usage',
				label: 'Subscription Metered Usage Records',
				description: 'Metered billing usage records associated with customer subscriptions.',
				defaultRetentionDays: 730,
				minRetentionDays: 90,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'contract',
				supportsHardDelete: true,
				legalHoldDefault: false,
			),
			new DataSubjectCategoryDescriptor(
				categoryKey: 'subscription_dunning_attempts',
				label: 'Subscription Dunning Attempts & Card Update Tokens',
				description: 'Failed-payment recovery attempt logs and expired/revoked card-update tokens.',
				defaultRetentionDays: 730,
				minRetentionDays: 90,
				maxRetentionDays: 3650,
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
		if (!$subject->hasUserId()) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-ecommerce-subscriptions');
		}

		$table = $this->tableNames->resolve('ecommerce_subscriptions');
		$where = 'user_id = :uid';
		$params = ['uid' => $subject->userId];
		if ($context->siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, plan_id, gateway_code, state, current_period_start, current_period_end, dunning_status, dunning_attempt_count, grace_period_ends_at FROM %s WHERE %s ORDER BY id DESC LIMIT 500', $table, $where),
			$params,
		);

		$attemptRows = [];
		if ([] !== $rows) {
			$attemptsTable = $this->tableNames->resolve('ecommerce_subscription_dunning_attempts');
			$subIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
			$attemptWhere = sprintf('subscription_id IN (%s)', implode(',', $subIds));
			$attemptParams = [];
			if ($context->siteId > 0) {
				$attemptWhere .= ' AND site_id = :siteId';
				$attemptParams['siteId'] = $context->siteId;
			}
			$attemptRows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT subscription_id, attempt_number, source, status, decline_type, attempted_at FROM %s WHERE %s ORDER BY attempted_at DESC LIMIT 500',
					$attemptsTable,
					$attemptWhere,
				),
				$attemptParams,
			);
		}

		$records = [];
		if ([] !== $rows) {
			$records['subscriptions'] = $rows;
		}
		if ([] !== $attemptRows) {
			$records['dunning_attempts'] = $attemptRows;
		}

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-ecommerce-subscriptions',
			records: $records,
			recordCount: \count($rows) + \count($attemptRows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId()) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-ecommerce-subscriptions');
		}

		$table = $this->tableNames->resolve('ecommerce_subscriptions');
		$where = 'user_id = :uid';
		$params = ['uid' => $subject->userId];
		if ($context->siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$activeCount = (int) $this->connection->fetchOne(
			sprintf("SELECT COUNT(*) FROM %s WHERE %s AND state IN ('active', 'trialing', 'past_due', 'paused')", $table, $where),
			$params,
		);
		if ($activeCount > 0 && !$context->allowLegalHoldOverride) {
			return new DataSubjectErasureResult(
				contributorKey: self::KEY,
				pluginSlug: 'iikiti-ecommerce-subscriptions',
				outcome: DataSubjectErasureOutcome::BLOCKED,
				affectedCount: 0,
				retainedCount: $activeCount,
				blockingReason: sprintf('Subject has %d active/non-terminal subscription(s); cancel subscriptions before erasing.', $activeCount),
			);
		}

		$scrubbed = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s
				 SET payment_method_token_ref = NULL, external_subscription_id = NULL, external_customer_id = NULL, last_failure_code = NULL, last_failure_message = NULL
				 WHERE %s AND state NOT IN ('active', 'trialing', 'past_due', 'paused')",
				$table,
				$where,
			),
			$params,
		);

		$attemptsTable = $this->tableNames->resolve('ecommerce_subscription_dunning_attempts');
		$attemptScrubWhere = sprintf(
			"subscription_id IN (SELECT id FROM %s WHERE %s AND state NOT IN ('active', 'trialing', 'past_due', 'paused'))",
			$table,
			$where,
		);
		if ($context->siteId > 0) {
			$attemptScrubWhere .= ' AND site_id = :siteId';
		}
		$attemptsScrubbed = (int) $this->connection->executeStatement(
			sprintf(
				'UPDATE %s SET failure_message = NULL, gateway_reference = NULL, decline_code = NULL WHERE %s',
				$attemptsTable,
				$attemptScrubWhere,
			),
			$params,
		);

		$tokensTable = $this->tableNames->resolve('ecommerce_subscription_card_update_tokens');
		$tokenWhere = 'user_id = :uid';
		if ($context->siteId > 0) {
			$tokenWhere .= ' AND site_id = :siteId';
		}
		$tokensDeleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE %s', $tokensTable, $tokenWhere),
			$params,
		);

		$totalAffected = $scrubbed + $attemptsScrubbed + $tokensDeleted;

		return 0 === $totalAffected ?
			DataSubjectErasureResult::noData(self::KEY, 'iikiti-ecommerce-subscriptions') :
			new DataSubjectErasureResult(
				contributorKey: self::KEY,
				pluginSlug: 'iikiti-ecommerce-subscriptions',
				outcome: DataSubjectErasureOutcome::ANONYMIZED,
				affectedCount: $totalAffected,
				retainedCount: $scrubbed + $attemptsScrubbed,
				legalHoldReason: 'Terminal subscription billing rows and attempt ledgers retained with payment refs, customer refs, and failure messages scrubbed; card-update tokens deleted.',
			);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('subscription_dunning_attempts' === $categoryKey) {
			$attemptsTable = $this->tableNames->resolve('ecommerce_subscription_dunning_attempts');
			$tokensTable = $this->tableNames->resolve('ecommerce_subscription_card_update_tokens');
			$cutoffStr = $cutoff->format('Y-m-d H:i:s');
			$attemptWhere = 'attempted_at < :cutoff';
			$tokenWhere = '(expires_at < :cutoff OR used_at < :cutoff OR revoked_at < :cutoff)';
			$params = ['cutoff' => $cutoffStr];
			if (null !== $siteId && $siteId > 0) {
				$attemptWhere .= ' AND site_id = :siteId';
				$tokenWhere .= ' AND site_id = :siteId';
				$params['siteId'] = $siteId;
			}

			if ($dryRun) {
				$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $attemptsTable, $attemptWhere), $params);
				$count += (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $tokensTable, $tokenWhere), $params);

				return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-subscriptions', $categoryKey, $count, 0, true);
			}

			$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $attemptsTable, $attemptWhere), $params);
			$deleted += (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $tokensTable, $tokenWhere), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-subscriptions', $categoryKey, $deleted, 0, false);
		}

		if ('subscription_usage' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-subscriptions', $categoryKey, 0, 0, $dryRun);
		}

		$table = $this->tableNames->resolve('ecommerce_subscription_usage_records');
		$where = 'recorded_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-subscriptions', $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);

		return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-subscriptions', $categoryKey, $deleted, 0, false);
	}
}
