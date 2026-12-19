<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Spam\FormSpamIdentifierService;

/**
 * Enforces privacy/law-compliance retention policies: deletes expired spam,
 * deletes expired submissions, and anonymizes PII fields on aged submissions.
 */
final readonly class FormSubmissionRetentionService
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private FormDefinitionRepository $forms,
		private ?AuditRecorder $auditRecorder = null,
		private ?FormSpamIdentifierService $spamIdentifierService = null,
		private ?AssetStorageInterface $assetStorage = null,
	) {
	}

	/** @return array{spamDeleted:int,expiredDeleted:int,anonymized:int} */
	public function run(?int $siteId = null, ?string $formSlug = null, bool $dryRun = false): array
	{
		$criteria = [];
		if (null !== $siteId && $siteId > 0) {
			$criteria['siteId'] = $siteId;
		}
		if (null !== $formSlug && '' !== trim($formSlug)) {
			$criteria['slug'] = strtolower(trim($formSlug));
		}

		$table = $this->tableNames->resolve('form_submissions');
		$spamDeleted = 0;
		$expiredDeleted = 0;
		$anonymized = 0;

		foreach ($this->forms->findBy($criteria) as $form) {
			if (null === $form->getId()) {
				continue;
			}
			$ret = $form->getRetentionConfig();
			$spamDays = is_numeric($ret['spamRetentionDays'] ?? null) ? max(1, (int) $ret['spamRetentionDays']) : 30;
			$spamCutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('-%d days', $spamDays))->format('Y-m-d H:i:sP');

			if ($dryRun) {
				$spamDeleted += (int) $this->connection->fetchOne(
					sprintf("SELECT COUNT(*) FROM %s WHERE form_id = :fid AND status = 'spam' AND created_at < :cutoff", $table),
					['fid' => $form->getId(), 'cutoff' => $spamCutoff],
				);
			} else {
				$this->purgeDocumentsForCondition("form_id = :fid AND status = 'spam' AND created_at < :cutoff", ['fid' => $form->getId(), 'cutoff' => $spamCutoff]);
				$spamDeleted += (int) $this->connection->executeStatement(
					sprintf("DELETE FROM %s WHERE form_id = :fid AND status = 'spam' AND created_at < :cutoff", $table),
					['fid' => $form->getId(), 'cutoff' => $spamCutoff],
				);
			}

			$mode = (string) ($ret['mode'] ?? 'indefinite');
			if ('delete_after_days' === $mode && is_numeric($ret['retentionDays'] ?? null) && (int) $ret['retentionDays'] > 0) {
				$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('-%d days', (int) $ret['retentionDays']))->format('Y-m-d H:i:sP');
				if ($dryRun) {
					$expiredDeleted += (int) $this->connection->fetchOne(
						sprintf('SELECT COUNT(*) FROM %s WHERE form_id = :fid AND created_at < :cutoff', $table),
						['fid' => $form->getId(), 'cutoff' => $cutoff],
					);
				} else {
					$this->purgeDocumentsForCondition('form_id = :fid AND created_at < :cutoff', ['fid' => $form->getId(), 'cutoff' => $cutoff]);
					$expiredDeleted += (int) $this->connection->executeStatement(
						sprintf('DELETE FROM %s WHERE form_id = :fid AND created_at < :cutoff', $table),
						['fid' => $form->getId(), 'cutoff' => $cutoff],
					);
				}
			} elseif ('anonymize_after_days' === $mode && is_numeric($ret['anonymizeAfterDays'] ?? null) && (int) $ret['anonymizeAfterDays'] > 0) {
				$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('-%d days', (int) $ret['anonymizeAfterDays']))->format('Y-m-d H:i:sP');
				if ($dryRun) {
					$anonymized += (int) $this->connection->fetchOne(
						sprintf('SELECT COUNT(*) FROM %s WHERE form_id = :fid AND anonymized_at IS NULL AND created_at < :cutoff', $table),
						['fid' => $form->getId(), 'cutoff' => $cutoff],
					);
				} else {
					$this->purgeDocumentsForCondition('form_id = :fid AND anonymized_at IS NULL AND created_at < :cutoff', ['fid' => $form->getId(), 'cutoff' => $cutoff]);
					$anonymized += (int) $this->connection->executeStatement(
						sprintf("UPDATE %s SET payload = '{\"anonymized\":true}'::jsonb, meta_json = '{}'::jsonb, ip_hash = NULL, user_agent = NULL, referer_url = NULL, page_url = NULL, submitter_user_id = NULL, search_text = '', anonymized_at = NOW(), updated_at = NOW() WHERE form_id = :fid AND anonymized_at IS NULL AND created_at < :cutoff", $table),
						['fid' => $form->getId(), 'cutoff' => $cutoff],
					);
				}
			}
		}

		if (!$dryRun) {
			$draftsTable = $this->tableNames->resolve('form_drafts');
			if (null !== $siteId && $siteId > 0) {
				$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id = :siteId AND expires_at <= NOW()', $draftsTable), ['siteId' => $siteId]);
			} else {
				$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE expires_at <= NOW()', $draftsTable));
			}
		}

		$this->spamIdentifierService?->pruneOrphaned($siteId, 180, $dryRun);

		if (!$dryRun) {
			$totalDeleted = $spamDeleted + $expiredDeleted;
			if ($totalDeleted > 0) {
				$this->auditRecorder?->record(
					summary: sprintf('Pruned %d form submission(s) (%d spam, %d expired)', $totalDeleted, $spamDeleted, $expiredDeleted),
					action: 'form_submission_deleted',
					objectType: 'form_submissions',
					details: [
						'spam_deleted' => $spamDeleted,
						'expired_deleted' => $expiredDeleted,
						'form_slug' => $formSlug,
					],
					siteId: null !== $siteId && $siteId > 0 ? $siteId : null,
					actorType: 'system',
				);
			}
			if ($anonymized > 0) {
				$this->auditRecorder?->record(
					summary: sprintf('Anonymized %d aged form submission(s)', $anonymized),
					action: 'form_submission_anonymized',
					objectType: 'form_submissions',
					details: [
						'anonymized' => $anonymized,
						'form_slug' => $formSlug,
					],
					siteId: null !== $siteId && $siteId > 0 ? $siteId : null,
					actorType: 'system',
				);
			}
		}

		return ['spamDeleted' => $spamDeleted, 'expiredDeleted' => $expiredDeleted, 'anonymized' => $anonymized];
	}

	/**
	 * Deletes generated PDF blobs and rows for submissions matching the retention condition.
	 *
	 * @param array<string, mixed> $params
	 */
	private function purgeDocumentsForCondition(string $whereSql, array $params): void
	{
		$subTable = $this->tableNames->resolve('form_submissions');
		$docTable = $this->tableNames->resolve('form_submission_documents');
		$subIds = $this->connection->fetchFirstColumn(
			sprintf('SELECT id FROM %s WHERE %s', $subTable, $whereSql),
			$params,
		);
		if ([] === $subIds) {
			return;
		}
		$ids = array_map('intval', $subIds);
		$keys = $this->connection->fetchFirstColumn(
			sprintf('SELECT storage_key FROM %s WHERE submission_id IN (:ids)', $docTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);
		if (null !== $this->assetStorage) {
			foreach ($keys as $key) {
				if (is_string($key) && '' !== $key) {
					try {
						if ($this->assetStorage->exists($key)) {
							$this->assetStorage->delete($key);
						}
					} catch (\Throwable) {
						// Best-effort blob cleanup.
					}
				}
			}
		}
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE submission_id IN (:ids)', $docTable),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);
	}
}
