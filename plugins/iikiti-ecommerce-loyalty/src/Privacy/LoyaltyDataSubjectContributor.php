<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Privacy;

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
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;

final readonly class LoyaltyDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-loyalty.records';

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
		return EcommerceLoyaltyBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Loyalty Points & VIP Tiers';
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
				categoryKey: 'loyalty_points_and_tiers',
				label: 'Loyalty Points & VIP Tiers',
				description: 'Loyalty balances, points ledger history, VIP tier history, and optional birthday month/day.',
				defaultRetentionDays: 2555,
				minRetentionDays: 365,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'contract',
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
		$records = [];
		$count = 0;

		if ($subject->hasUserId()) {
			$accountsTable = $this->tableNames->resolve('ecommerce_loyalty_accounts');
			$ledgerTable = $this->tableNames->resolve('ecommerce_loyalty_ledger');
			$historyTable = $this->tableNames->resolve('ecommerce_loyalty_tier_history');
			$maxPerCategory = max(1, min(10_000, $context->maxRecordsPerCategory));

			$whereSite = $context->siteId > 0 ? 'site_id = :siteId AND ' : '';
			$params = ['userId' => $subject->userId];
			if ($context->siteId > 0) {
				$params['siteId'] = $context->siteId;
			}

			/** @var list<array<string, mixed>> $accounts */
			$accounts = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT id, site_id, balance_points, lifetime_earned_points, lifetime_redeemed_points, current_tier_id, birth_month, birth_day, created_at, updated_at
					FROM %s
					WHERE %suser_id = :userId
					ORDER BY id ASC
					LIMIT %d',
					$accountsTable,
					$whereSite,
					$maxPerCategory,
				),
				$params,
			);
			if ([] !== $accounts) {
				$records['loyalty_accounts'] = $accounts;
				$count += \count($accounts);

				foreach ($accounts as $account) {
					$accountId = (int) $account['id'];
					$accountSiteId = (int) $account['site_id'];
					$ledgerLimit = max(0, $maxPerCategory - \count($records['loyalty_ledger'] ?? []));
					if ($ledgerLimit > 0) {
						$ledger = $this->connection->fetchAllAssociative(
							sprintf(
								'SELECT id, site_id, delta_points, balance_after_points, remaining_points, reason, expires_at, created_at
								FROM %s
								WHERE site_id = :siteId AND account_id = :accountId
								ORDER BY created_at DESC
								LIMIT %d',
								$ledgerTable,
								$ledgerLimit,
							),
							['siteId' => $accountSiteId, 'accountId' => $accountId],
						);
						if ([] !== $ledger) {
							$records['loyalty_ledger'] = array_merge($records['loyalty_ledger'] ?? [], $ledger);
							$count += \count($ledger);
						}
					}
					$historyLimit = max(0, $maxPerCategory - \count($records['loyalty_tier_history'] ?? []));
					if ($historyLimit > 0) {
						$history = $this->connection->fetchAllAssociative(
							sprintf(
								'SELECT id, site_id, from_tier_id, to_tier_id, qualifying_value, reason, created_at
								FROM %s
								WHERE site_id = :siteId AND account_id = :accountId
								ORDER BY created_at DESC
								LIMIT %d',
								$historyTable,
								$historyLimit,
							),
							['siteId' => $accountSiteId, 'accountId' => $accountId],
						);
						if ([] !== $history) {
							$records['loyalty_tier_history'] = array_merge($records['loyalty_tier_history'] ?? [], $history);
							$count += \count($history);
						}
					}
				}
			}
		}

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceLoyaltyBundle::PLUGIN_SLUG,
			records: $records,
			recordCount: $count,
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId()) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceLoyaltyBundle::PLUGIN_SLUG);
		}

		$whereSite = $context->siteId > 0 ? 'site_id = :siteId AND ' : '';
		$params = ['userId' => $subject->userId];
		if ($context->siteId > 0) {
			$params['siteId'] = $context->siteId;
		}

		$affected = (int) $this->connection->executeStatement(
			sprintf(
				'UPDATE %s
				SET birth_month = NULL, birth_day = NULL, birthday_locked_until = NULL, updated_at = date_trunc(\'second\', NOW())
				WHERE %suser_id = :userId',
				$this->tableNames->resolve('ecommerce_loyalty_accounts'),
				$whereSite,
			),
			$params,
		);

		return 0 === $affected ?
			DataSubjectErasureResult::noData(self::KEY, EcommerceLoyaltyBundle::PLUGIN_SLUG) :
			new DataSubjectErasureResult(self::KEY, EcommerceLoyaltyBundle::PLUGIN_SLUG, DataSubjectErasureOutcome::ANONYMIZED, $affected);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, EcommerceLoyaltyBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
	}
}
