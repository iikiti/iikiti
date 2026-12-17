<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy\Contributor;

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
 * Retention contributor for operational {@see \iikiti\CMS\Entity\FirewallVisitor} records.
 */
final readonly class FirewallVisitorDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'core.firewall_visitor';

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
		return 'Core Firewall Visitors';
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
				categoryKey: 'firewall_visitors',
				label: 'Firewall Visitors',
				description: 'Aggregated visitor IP addresses, resolved hostnames, and visit timestamps observed by the request firewall.',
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
		return DataSubjectExportResult::empty(self::KEY, 'core');
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		return DataSubjectErasureResult::noData(self::KEY, 'core');
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('firewall_visitors' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'core', $categoryKey, 0, 0, $dryRun);
		}

		$table = $this->tableNames->resolve('firewall_visitors');
		$where = 'last_seen_at < :cutoff';
		$params = ['cutoff' => $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
		if (null !== $siteId && $siteId >= 0) {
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
