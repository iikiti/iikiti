<?php

declare(strict_types=1);

namespace iikiti\Extension\CspReporting\Privacy;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\RetentionAction;
use iikiti\CMS\Privacy\RetentionPruneResult;

/**
 * Retention contributor for `csp_reports` (stores `client_ip` and `user_agent`).
 */
final readonly class CspReportingDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-csp-reporting.reports';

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
		return 'iikiti-csp-reporting';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'CSP Violation Reports';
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
				categoryKey: 'csp_reports',
				label: 'CSP Violation Reports (Client IP & User Agent)',
				description: 'Browser-submitted Content-Security-Policy violation reports containing client IP and user agent.',
				defaultRetentionDays: 30,
				minRetentionDays: 1,
				maxRetentionDays: 365,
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
		return DataSubjectExportResult::empty(self::KEY, 'iikiti-csp-reporting');
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		return DataSubjectErasureResult::noData(self::KEY, 'iikiti-csp-reporting');
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('csp_reports' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-csp-reporting', $categoryKey, 0, 0, $dryRun);
		}

		$table = $this->tableNames->resolve('csp_reports');
		$where = 'created_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-csp-reporting', $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);

		return new RetentionPruneResult(self::KEY, 'iikiti-csp-reporting', $categoryKey, $deleted, 0, false);
	}
}
