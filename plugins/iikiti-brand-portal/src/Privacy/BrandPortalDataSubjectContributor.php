<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Privacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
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
 * Tenant-isolated DSAR & retention contributor for external partner emails in
 * `brand_portal_download_requests` and `brand_portal_review_feedback`.
 */
final readonly class BrandPortalDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-brand-portal.partner_records';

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
		return 'iikiti-brand-portal';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Brand Portal Partner Requests & Review Feedback';
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 0;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'brand_portal_partner_data',
				label: 'Brand Portal Download Requests & Feedback',
				description: 'Partner names, emails, companies, and review comments submitted on Brand Portals and DAM Share Links.',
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
		$email = strtolower(trim((string) $subject->email));
		if ('' === $email) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-brand-portal');
		}

		$reqTable = $this->tableNames->resolve('brand_portal_download_requests');
		$fbTable = $this->tableNames->resolve('brand_portal_review_feedback');
		$limit = max(1, min(1000, $context->maxRecordsPerCategory));

		$params = ['email' => $email, 'limit' => $limit];
		$types = ['limit' => ParameterType::INTEGER];
		$siteClause = '';
		if ($context->siteId > 0) {
			$siteClause = ' AND site_id = :site_id';
			$params['site_id'] = $context->siteId;
			$types['site_id'] = ParameterType::INTEGER;
		}

		$requests = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, requester_name, requester_email, requester_company, usage_reason, status, created_at FROM %s WHERE requester_email = :email%s ORDER BY created_at DESC LIMIT :limit', $reqTable, $siteClause),
			$params,
			$types,
		);
		$feedback = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, share_link_id, asset_id, reviewer_name, reviewer_email, decision, comment, created_at FROM %s WHERE reviewer_email = :email%s ORDER BY created_at DESC LIMIT :limit', $fbTable, $siteClause),
			$params,
			$types,
		);

		if ([] === $requests && [] === $feedback) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-brand-portal');
		}

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-brand-portal',
			records: [
				'download_requests' => $requests,
				'review_feedback' => $feedback,
			],
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		$email = strtolower(trim((string) $subject->email));
		if ('' === $email) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-brand-portal');
		}

		$reqTable = $this->tableNames->resolve('brand_portal_download_requests');
		$fbTable = $this->tableNames->resolve('brand_portal_review_feedback');

		$params = ['email' => $email];
		$types = [];
		$siteClause = '';
		if ($context->siteId > 0) {
			$siteClause = ' AND site_id = :site_id';
			$params['site_id'] = $context->siteId;
			$types['site_id'] = ParameterType::INTEGER;
		}

		$dlDeleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE requester_email = :email%s', $reqTable, $siteClause),
			$params,
			$types,
		);
		$fbDeleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE reviewer_email = :email%s', $fbTable, $siteClause),
			$params,
			$types,
		);
		$total = $dlDeleted + $fbDeleted;

		if (0 === $total) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-brand-portal');
		}

		return new DataSubjectErasureResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-brand-portal',
			outcome: DataSubjectErasureOutcome::ERASED,
			affectedCount: $total,
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('brand_portal_partner_data' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-brand-portal', $categoryKey, 0, 0, $dryRun);
		}

		$reqTable = $this->tableNames->resolve('brand_portal_download_requests');
		$fbTable = $this->tableNames->resolve('brand_portal_review_feedback');
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:s')];
		$types = [];
		$siteClause = '';
		if (null !== $siteId && $siteId > 0) {
			$siteClause = ' AND site_id = :site_id';
			$params['site_id'] = $siteId;
			$types['site_id'] = ParameterType::INTEGER;
		}

		if ($dryRun) {
			$c1 = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE created_at < :cutoff%s', $reqTable, $siteClause), $params, $types);
			$c2 = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE created_at < :cutoff%s', $fbTable, $siteClause), $params, $types);

			return new RetentionPruneResult(self::KEY, 'iikiti-brand-portal', $categoryKey, $c1 + $c2, 0, true);
		}

		$d1 = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE created_at < :cutoff%s', $reqTable, $siteClause), $params, $types);
		$d2 = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE created_at < :cutoff%s', $fbTable, $siteClause), $params, $types);

		return new RetentionPruneResult(self::KEY, 'iikiti-brand-portal', $categoryKey, $d1 + $d2, $d1 + $d2, false);
	}
}
