<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Privacy;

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

final readonly class EcommercePromotionsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-promotions.redemptions';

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
		return 'iikiti-ecommerce-promotions';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Promotion Redemptions';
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
				categoryKey: 'promotion_redemptions',
				label: 'Coupon & Promotion Redemptions',
				description: 'Records of coupon redemptions keyed by customer identifier or email hash.',
				defaultRetentionDays: 365,
				minRetentionDays: 30,
				maxRetentionDays: 1825,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'legitimate_interest',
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
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-ecommerce-promotions');
		}

		$table = $this->tableNames->resolve('ecommerce_promotion_redemptions');
		[$where, $params] = $this->buildMatch($subject, $context->siteId);

		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, coupon_id, order_id, redeemed_at FROM %s WHERE %s ORDER BY id DESC LIMIT 1000', $table, $where),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-ecommerce-promotions',
			records: [] === $rows ? [] : ['promotion_redemptions' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-ecommerce-promotions');
		}

		$table = $this->tableNames->resolve('ecommerce_promotion_redemptions');
		[$where, $params] = $this->buildMatch($subject, $context->siteId);

		$affected = (int) $this->connection->executeStatement(
			sprintf("UPDATE %s SET customer_key = CONCAT('anonymized-', id), customer_email_hash = NULL WHERE %s", $table, $where),
			$params,
		);

		return 0 === $affected ?
			DataSubjectErasureResult::noData(self::KEY, 'iikiti-ecommerce-promotions') :
			new DataSubjectErasureResult(self::KEY, 'iikiti-ecommerce-promotions', DataSubjectErasureOutcome::ANONYMIZED, $affected);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('promotion_redemptions' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-promotions', $categoryKey, 0, 0, $dryRun);
		}

		$table = $this->tableNames->resolve('ecommerce_promotion_redemptions');
		$where = 'redeemed_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-promotions', $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);

		return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-promotions', $categoryKey, $deleted, 0, false);
	}

	/**
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function buildMatch(DataSubjectIdentifier $subject, int $siteId): array
	{
		$or = [];
		$params = [];
		if ($subject->hasUserId()) {
			$or[] = 'customer_key = :ukey';
			$params['ukey'] = 'user:'.$subject->userId;
		}
		if ($subject->hasEmail()) {
			$or[] = 'customer_email_hash = :ehash';
			$params['ehash'] = hash('sha256', (string) $subject->email);
		}
		$where = '('.implode(' OR ', $or).')';
		if ($siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		return [$where, $params];
	}
}
