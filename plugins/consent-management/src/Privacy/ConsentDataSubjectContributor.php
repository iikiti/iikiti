<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Privacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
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

final readonly class ConsentDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'consent-management.consent';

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
		return 'consent-management';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Consent Management Records & Receipts';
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
				categoryKey: 'consent_receipts',
				label: 'Consent Proof Receipts',
				description: 'Statutory proof-of-consent receipts (GDPR Art. 7(1)) and cross-site sync tokens.',
				defaultRetentionDays: 1095,
				minRetentionDays: 30,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'legal_obligation',
				supportsHardDelete: false,
				legalHoldDefault: true,
			),
		];
	}

	#[\Override]
	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		if (!$subject->hasUserId() && !$subject->hasSubjectId()) {
			return DataSubjectExportResult::empty(self::KEY, 'consent-management');
		}

		$recordsTable = $this->tableNames->resolve('consent_records');
		$receiptsTable = $this->tableNames->resolve('consent_receipts');
		[$where, $params] = $this->buildMatchClause($subject, $context->siteId);

		try {
			$records = $this->connection->fetchAllAssociative(
				sprintf('SELECT id, site_id, legal_framework, geo_country, geo_region, categories_json, consented_at, expires_at FROM %s WHERE %s ORDER BY id DESC LIMIT 1000', $recordsTable, $where),
				$params,
			);
			$receipts = $this->connection->fetchAllAssociative(
				sprintf('SELECT id, site_id, event_type, proof_token, geo_country, geo_region, categories_json, created_at FROM %s WHERE %s ORDER BY id DESC LIMIT 2000', $receiptsTable, $where),
				$params,
			);
		} catch (TableNotFoundException) {
			return DataSubjectExportResult::empty(self::KEY, 'consent-management');
		}

		$total = \count($records) + \count($receipts);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'consent-management',
			records: 0 === $total ? [] : ['consent_records' => $records, 'consent_receipts' => $receipts],
			recordCount: $total,
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId() && !$subject->hasSubjectId()) {
			return DataSubjectErasureResult::noData(self::KEY, 'consent-management');
		}

		$recordsTable = $this->tableNames->resolve('consent_records');
		$receiptsTable = $this->tableNames->resolve('consent_receipts');
		$tokensTable = $this->tableNames->resolve('consent_sync_tokens');
		[$where, $params] = $this->buildMatchClause($subject, $context->siteId);

		try {
			$deletedRecords = (int) $this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE %s', $recordsTable, $where),
				$params,
			);

			if ($subject->hasSubjectId()) {
				$this->connection->executeStatement(
					sprintf('DELETE FROM %s WHERE subject_id = :sid', $tokensTable),
					['sid' => $subject->subjectId],
				);
			}

			// Retain statutory proof receipts under GDPR Art. 7(1) while scrubbing direct PII.
			$pseudonymizedReceipts = (int) $this->connection->executeStatement(
				sprintf('UPDATE %s SET user_id = NULL, ip_address = NULL, user_agent = NULL WHERE %s', $receiptsTable, $where),
				$params,
			);
		} catch (TableNotFoundException) {
			return DataSubjectErasureResult::noData(self::KEY, 'consent-management');
		}

		if (0 === $deletedRecords && 0 === $pseudonymizedReceipts) {
			return DataSubjectErasureResult::noData(self::KEY, 'consent-management');
		}

		return new DataSubjectErasureResult(
			contributorKey: self::KEY,
			pluginSlug: 'consent-management',
			outcome: $pseudonymizedReceipts > 0 ? DataSubjectErasureOutcome::RETAINED_LEGAL_HOLD : DataSubjectErasureOutcome::ERASED,
			affectedCount: $deletedRecords + $pseudonymizedReceipts,
			retainedCount: $pseudonymizedReceipts,
			legalHoldReason: $pseudonymizedReceipts > 0 ?
				'Consent receipts retained for statutory proof of consent (GDPR Art. 7(1)) with user_id, IP address, and user agent scrubbed.' :
				null,
			details: ['deleted_records' => $deletedRecords, 'pseudonymized_receipts' => $pseudonymizedReceipts],
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('consent_receipts' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'consent-management', $categoryKey, 0, 0, $dryRun);
		}

		$receiptsTable = $this->tableNames->resolve('consent_receipts');
		$where = 'created_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		try {
			if ($dryRun) {
				$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $receiptsTable, $where), $params);

				return new RetentionPruneResult(self::KEY, 'consent-management', $categoryKey, $count, 0, true);
			}

			$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $receiptsTable, $where), $params);

			return new RetentionPruneResult(self::KEY, 'consent-management', $categoryKey, $deleted, 0, false);
		} catch (TableNotFoundException) {
			return new RetentionPruneResult(self::KEY, 'consent-management', $categoryKey, 0, 0, $dryRun);
		}
	}

	/**
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function buildMatchClause(DataSubjectIdentifier $subject, int $siteId): array
	{
		$or = [];
		$params = [];
		if ($subject->hasUserId()) {
			$or[] = 'user_id = :uid';
			$params['uid'] = $subject->userId;
		}
		if ($subject->hasSubjectId()) {
			$or[] = 'subject_id = :subj';
			$params['subj'] = $subject->subjectId;
		}
		$where = '('.implode(' OR ', $or).')';
		if ($siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		return [$where, $params];
	}
}
