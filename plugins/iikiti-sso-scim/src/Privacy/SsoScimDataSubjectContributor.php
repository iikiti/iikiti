<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Privacy;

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

final readonly class SsoScimDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-sso-scim.resources';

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
		return 'iikiti-sso-scim';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'SCIM 2.0 Provisioned User Resources';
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
				categoryKey: 'scim_user_resources',
				label: 'SCIM Synced User Attributes',
				description: 'External IdP SCIM 2.0 resource mappings and synced user attributes.',
				defaultRetentionDays: null,
				minRetentionDays: 30,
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
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-sso-scim');
		}

		$table = $this->tableNames->resolve('scim_resources');
		$clientsTable = $this->tableNames->resolve('scim_clients');
		$where = "r.resource_type = 'User' AND r.cms_object_id = :uid";
		$params = ['uid' => $subject->userId];
		if ($context->siteId > 0) {
			$where .= ' AND c.site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT r.id, r.client_id, r.scim_id, r.external_id, r.active, r.attributes, r.created_at
				 FROM %s r
				 INNER JOIN %s c ON c.id = r.client_id
				 WHERE %s',
				$table,
				$clientsTable,
				$where,
			),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-sso-scim',
			records: [] === $rows ? [] : ['scim_resources' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId()) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-sso-scim');
		}

		$table = $this->tableNames->resolve('scim_resources');
		$clientsTable = $this->tableNames->resolve('scim_clients');
		$where = "resource_type = 'User' AND cms_object_id = :uid";
		$params = ['uid' => $subject->userId];
		if ($context->siteId > 0) {
			$where .= sprintf(' AND client_id IN (SELECT id FROM %s WHERE site_id = :siteId)', $clientsTable);
			$params['siteId'] = $context->siteId;
		}

		$deleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE %s', $table, $where),
			$params,
		);

		return 0 === $deleted ?
			DataSubjectErasureResult::noData(self::KEY, 'iikiti-sso-scim') :
			new DataSubjectErasureResult(self::KEY, 'iikiti-sso-scim', DataSubjectErasureOutcome::ERASED, $deleted);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, 'iikiti-sso-scim', $categoryKey, 0, 0, $dryRun);
	}
}
