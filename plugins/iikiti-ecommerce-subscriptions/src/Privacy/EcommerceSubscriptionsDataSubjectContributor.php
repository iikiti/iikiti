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
			sprintf('SELECT id, site_id, plan_id, gateway_code, state, current_period_start, current_period_end FROM %s WHERE %s ORDER BY id DESC LIMIT 500', $table, $where),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-ecommerce-subscriptions',
			records: [] === $rows ? [] : ['subscriptions' => $rows],
			recordCount: \count($rows),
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
				 SET payment_method_token_ref = NULL, external_subscription_id = NULL
				 WHERE %s AND state NOT IN ('active', 'trialing', 'past_due', 'paused')",
				$table,
				$where,
			),
			$params,
		);

		return 0 === $scrubbed ?
			DataSubjectErasureResult::noData(self::KEY, 'iikiti-ecommerce-subscriptions') :
			new DataSubjectErasureResult(
				contributorKey: self::KEY,
				pluginSlug: 'iikiti-ecommerce-subscriptions',
				outcome: DataSubjectErasureOutcome::ANONYMIZED,
				affectedCount: $scrubbed,
				retainedCount: $scrubbed,
				legalHoldReason: 'Terminal subscription billing rows retained with payment method tokens scrubbed.',
			);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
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
