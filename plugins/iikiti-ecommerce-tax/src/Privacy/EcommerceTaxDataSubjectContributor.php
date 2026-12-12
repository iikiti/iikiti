<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Privacy;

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

final readonly class EcommerceTaxDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-tax.exemptions';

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
		return 'iikiti-ecommerce-tax';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Tax Exemptions';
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
				categoryKey: 'tax_exemptions',
				label: 'Customer Tax Exemption Certificates',
				description: 'User-linked tax exemption jurisdiction and certificate references.',
				defaultRetentionDays: 2555,
				minRetentionDays: 365,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'legal_obligation',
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
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-ecommerce-tax');
		}

		$table = $this->tableNames->resolve('ecommerce_tax_exemptions');
		$where = 'user_id = :uid';
		$params = ['uid' => $subject->userId];
		if ($context->siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, country_code, region_code, certificate_ref, verified_at, expires_at FROM %s WHERE %s ORDER BY id DESC', $table, $where),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-ecommerce-tax',
			records: [] === $rows ? [] : ['tax_exemptions' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId()) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-ecommerce-tax');
		}

		$table = $this->tableNames->resolve('ecommerce_tax_exemptions');
		$where = 'user_id = :uid';
		$params = ['uid' => $subject->userId];
		if ($context->siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);

		return 0 === $deleted ?
			DataSubjectErasureResult::noData(self::KEY, 'iikiti-ecommerce-tax') :
			new DataSubjectErasureResult(self::KEY, 'iikiti-ecommerce-tax', DataSubjectErasureOutcome::ERASED, $deleted);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-tax', $categoryKey, 0, 0, $dryRun);
	}
}
