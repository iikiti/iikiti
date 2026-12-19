<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Privacy\DataSubjectAttachment;
use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureOutcome;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\ErasureStrategy;
use iikiti\CMS\Privacy\RetentionAction;
use iikiti\CMS\Privacy\RetentionPruneResult;
use iikiti\CMS\Storage\AssetStorageInterface;

final readonly class FormsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-forms.submissions';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ?AssetStorageInterface $assetStorage = null,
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
		return 'iikiti-forms';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Form Submissions, Attachments & Deliveries';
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
				categoryKey: 'form_submissions',
				label: 'Form Submissions & Attachments',
				description: 'Submitted form payloads, uploaded attachments, notes, and notification/integration delivery snapshots.',
				defaultRetentionDays: 365,
				minRetentionDays: 1,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'consent',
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
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-forms');
		}

		$matchedRows = $this->fetchExactMatchingSubmissions($subject, $context->siteId, max(1, min(5_000, $context->maxRecordsPerCategory)));
		$draftRows = $this->fetchMatchingDrafts($subject, $context->siteId);
		if ([] === $matchedRows && [] === $draftRows) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-forms');
		}

		$submissionIds = array_map(static fn (array $r): int => (int) $r['id'], $matchedRows);
		$attachments = [];
		if ($context->includeAttachments && [] !== $submissionIds) {
			$attTable = $this->tableNames->resolve('form_submission_attachments');
			$attRows = $this->connection->fetchAllAssociative(
				sprintf('SELECT original_filename, storage_key, mime_type, size_bytes FROM %s WHERE submission_id IN (:ids)', $attTable),
				['ids' => $submissionIds],
				['ids' => ArrayParameterType::INTEGER],
			);
			foreach ($attRows as $att) {
				$attachments[] = new DataSubjectAttachment(
					filename: (string) ($att['original_filename'] ?? 'attachment'),
					storageKey: (string) ($att['storage_key'] ?? ''),
					mimeType: (string) ($att['mime_type'] ?? 'application/octet-stream'),
					sizeBytes: (int) ($att['size_bytes'] ?? 0),
				);
			}

			$docTable = $this->tableNames->resolve('form_submission_documents');
			$docRows = $this->connection->fetchAllAssociative(
				sprintf('SELECT filename, storage_key, mime_type, size_bytes FROM %s WHERE submission_id IN (:ids)', $docTable),
				['ids' => $submissionIds],
				['ids' => ArrayParameterType::INTEGER],
			);
			foreach ($docRows as $doc) {
				$attachments[] = new DataSubjectAttachment(
					filename: (string) ($doc['filename'] ?? 'document.pdf'),
					storageKey: (string) ($doc['storage_key'] ?? ''),
					mimeType: (string) ($doc['mime_type'] ?? 'application/pdf'),
					sizeBytes: (int) ($doc['size_bytes'] ?? 0),
				);
			}
		}

		// Decode JSONB columns so DsarExportPackageBuilder::redactRecursive() inspects nested keys.
		$exportRows = array_map(static function (array $row): array {
			foreach (['payload', 'meta_json'] as $jsonCol) {
				if (isset($row[$jsonCol]) && \is_string($row[$jsonCol])) {
					try {
						$row[$jsonCol] = json_decode($row[$jsonCol], true, 512, JSON_THROW_ON_ERROR);
					} catch (\JsonException) {
					}
				}
			}

			return $row;
		}, $matchedRows);

		$records = [];
		if ([] !== $exportRows) {
			$records['form_submissions'] = $exportRows;
		}
		if ([] !== $draftRows) {
			$records['form_drafts'] = array_map(static function (array $row): array {
				unset($row['token_hash'], $row['recipient_email_hash']);
				foreach (['payload', 'pipeline_state'] as $jsonCol) {
					if (isset($row[$jsonCol]) && \is_string($row[$jsonCol])) {
						try {
							$row[$jsonCol] = json_decode($row[$jsonCol], true, 512, JSON_THROW_ON_ERROR);
						} catch (\JsonException) {
						}
					}
				}

				return $row;
			}, $draftRows);
		}

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-forms',
			records: $records,
			attachments: $attachments,
			recordCount: \count($exportRows) + \count($draftRows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-forms');
		}

		$matchedRows = $this->fetchExactMatchingSubmissions($subject, $context->siteId, 10_000);
		$draftsDeleted = $this->deleteMatchingDrafts($subject, $context->siteId);
		if ([] === $matchedRows) {
			return $draftsDeleted > 0 ?
				new DataSubjectErasureResult(self::KEY, 'iikiti-forms', DataSubjectErasureOutcome::ERASED, affectedCount: $draftsDeleted) :
				DataSubjectErasureResult::noData(self::KEY, 'iikiti-forms');
		}

		$ids = array_map(static fn (array $r): int => (int) $r['id'], $matchedRows);
		$subTable = $this->tableNames->resolve('form_submissions');

		$storageKeys = $this->scrubCompanionTables($ids);

		if (ErasureStrategy::DELETE === $context->strategy) {
			$deleted = (int) $this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE id IN (:ids)', $subTable),
				['ids' => $ids],
				['ids' => ArrayParameterType::INTEGER],
			);
			$this->deleteStorageKeys($storageKeys);

			return new DataSubjectErasureResult(self::KEY, 'iikiti-forms', DataSubjectErasureOutcome::ERASED, $deleted);
		}

		$anonymized = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s
				 SET payload = '{\"anonymized\":true}'::jsonb,
				     meta_json = '{}'::jsonb,
				     ip_hash = NULL,
				     user_agent = NULL,
				     referer_url = NULL,
				     page_url = NULL,
				     submitter_user_id = NULL,
				     search_text = '',
				     anonymized_at = NOW(),
				     updated_at = NOW()
				 WHERE id IN (:ids)",
				$subTable,
			),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);
		$this->deleteStorageKeys($storageKeys);

		return new DataSubjectErasureResult(self::KEY, 'iikiti-forms', DataSubjectErasureOutcome::ANONYMIZED, $anonymized);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('form_submissions' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-forms', $categoryKey, 0, 0, $dryRun);
		}

		$subTable = $this->tableNames->resolve('form_submissions');
		$where = 'anonymized_at IS NULL AND created_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $subTable, $where), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-forms', $categoryKey, 0, $count, true);
		}

		$ids = array_map(
			static fn (mixed $v): int => (int) $v,
			$this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE %s LIMIT 5000', $subTable, $where), $params),
		);
		if ([] === $ids) {
			return new RetentionPruneResult(self::KEY, 'iikiti-forms', $categoryKey, 0, 0, false);
		}

		$storageKeys = $this->scrubCompanionTables($ids);
		$anonymized = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s
				 SET payload = '{\"anonymized\":true}'::jsonb,
				     meta_json = '{}'::jsonb,
				     ip_hash = NULL,
				     user_agent = NULL,
				     referer_url = NULL,
				     page_url = NULL,
				     submitter_user_id = NULL,
				     search_text = '',
				     anonymized_at = NOW(),
				     updated_at = NOW()
				 WHERE id IN (:ids)",
				$subTable,
			),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);
		$this->deleteStorageKeys($storageKeys);

		return new RetentionPruneResult(self::KEY, 'iikiti-forms', $categoryKey, 0, $anonymized, false);
	}

	/**
	 * Fetches candidate submissions using escaped LIKE pre-filter and then verifies exact
	 * case-insensitive email match in decoded JSON payload values (preventing wildcard injection
	 * and substring false positives such as bob@a.com matching spongebob@a.com).
	 *
	 * @return list<array<string, mixed>>
	 */
	private function fetchExactMatchingSubmissions(DataSubjectIdentifier $subject, int $siteId, int $limit): array
	{
		$subTable = $this->tableNames->resolve('form_submissions');
		$or = [];
		$params = [];
		if ($subject->hasUserId()) {
			$or[] = 'submitter_user_id = :uid';
			$params['uid'] = $subject->userId;
		}
		if ($subject->hasEmail()) {
			$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $subject->email);
			$or[] = "LOWER(search_text) LIKE :emailLike ESCAPE '\\'";
			$params['emailLike'] = '%'.$escaped.'%';
		}
		$where = '('.implode(' OR ', $or).')';
		if ($siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		$candidates = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, form_id, submission_uuid, submitter_user_id, payload, meta_json, page_url, locale, status, created_at
				 FROM %s WHERE %s ORDER BY id DESC LIMIT %d',
				$subTable,
				$where,
				$limit,
			),
			$params,
		);

		$matched = [];
		foreach ($candidates as $row) {
			if ($subject->hasUserId() && isset($row['submitter_user_id']) && (int) $row['submitter_user_id'] === $subject->userId) {
				$matched[] = $row;
				continue;
			}
			if ($subject->hasEmail() && $this->payloadContainsExactEmail($row['payload'] ?? null, (string) $subject->email)) {
				$matched[] = $row;
			}
		}

		return $matched;
	}

	private function payloadContainsExactEmail(mixed $rawPayload, string $normalizedEmail): bool
	{
		if (\is_string($rawPayload)) {
			try {
				$rawPayload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				return false;
			}
		}
		if (!\is_array($rawPayload)) {
			return false;
		}

		$stack = [$rawPayload];
		while ([] !== $stack) {
			$current = array_pop($stack);
			foreach ($current as $v) {
				if (\is_string($v) && mb_strtolower(trim($v)) === $normalizedEmail) {
					return true;
				}
				if (\is_array($v)) {
					$stack[] = $v;
				}
			}
		}

		return false;
	}

	/**
	 * @param list<int> $ids
	 *
	 * @return list<string>
	 */
	private function scrubCompanionTables(array $ids): array
	{
		$attTable = $this->tableNames->resolve('form_submission_attachments');
		$rawKeys = $this->connection->fetchFirstColumn(
			sprintf('SELECT storage_key FROM %s WHERE submission_id IN (:ids)', $attTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);
		$storageKeys = array_values(array_filter($rawKeys, static fn (mixed $k): bool => \is_string($k) && '' !== $k));

		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE submission_id IN (:ids)', $attTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);

		$docTable = $this->tableNames->resolve('form_submission_documents');
		$docKeys = $this->connection->fetchFirstColumn(
			sprintf('SELECT storage_key FROM %s WHERE submission_id IN (:ids)', $docTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);
		foreach ($docKeys as $dk) {
			if (\is_string($dk) && '' !== $dk) {
				$storageKeys[] = $dk;
			}
		}
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE submission_id IN (:ids)', $docTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);

		$draftsTable = $this->tableNames->resolve('form_drafts');
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE completed_submission_id IN (:ids)', $draftsTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);

		$notifTable = $this->tableNames->resolve('form_notification_deliveries');
		$this->connection->executeStatement(
			sprintf("UPDATE %s SET recipient_email = 'redacted@anonymized.invalid', payload_snapshot = '{}'::jsonb WHERE submission_id IN (:ids)", $notifTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);

		$integTable = $this->tableNames->resolve('form_integration_deliveries');
		$this->connection->executeStatement(
			sprintf("UPDATE %s SET payload_snapshot = '{}'::jsonb WHERE submission_id IN (:ids)", $integTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);

		$notesTable = $this->tableNames->resolve('form_submission_notes');
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE submission_id IN (:ids)', $notesTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);

		return $storageKeys;
	}

	/**
	 * @param list<string> $storageKeys
	 */
	private function deleteStorageKeys(array $storageKeys): void
	{
		if (null === $this->assetStorage) {
			return;
		}
		foreach ($storageKeys as $key) {
			try {
				$this->assetStorage->delete($key);
			} catch (\Throwable) {
			}
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function fetchMatchingDrafts(DataSubjectIdentifier $subject, ?int $siteId): array
	{
		if (!$subject->hasEmail()) {
			return [];
		}
		$email = strtolower(trim((string) $subject->email));
		if ('' === $email) {
			return [];
		}
		$draftsTable = $this->tableNames->resolve('form_drafts');
		$sql = sprintf('SELECT * FROM %s WHERE LOWER(recipient_email) = :email', $draftsTable);
		$params = ['email' => $email];
		if (null !== $siteId && $siteId > 0) {
			$sql .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		return $this->connection->fetchAllAssociative($sql, $params);
	}

	private function deleteMatchingDrafts(DataSubjectIdentifier $subject, ?int $siteId): int
	{
		if (!$subject->hasEmail()) {
			return 0;
		}
		$email = strtolower(trim((string) $subject->email));
		if ('' === $email) {
			return 0;
		}
		$draftsTable = $this->tableNames->resolve('form_drafts');
		$sql = sprintf('DELETE FROM %s WHERE LOWER(recipient_email) = :email', $draftsTable);
		$params = ['email' => $email];
		if (null !== $siteId && $siteId > 0) {
			$sql .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		return (int) $this->connection->executeStatement($sql, $params);
	}
}
