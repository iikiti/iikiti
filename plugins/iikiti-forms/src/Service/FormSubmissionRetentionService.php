<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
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
					$anonymized += (int) $this->connection->executeStatement(
						sprintf("UPDATE %s SET payload = '{\"anonymized\":true}'::jsonb, ip_hash = NULL, user_agent = NULL, referer_url = NULL, page_url = NULL, submitter_user_id = NULL, search_text = '', anonymized_at = NOW(), updated_at = NOW() WHERE form_id = :fid AND anonymized_at IS NULL AND created_at < :cutoff", $table),
						['fid' => $form->getId(), 'cutoff' => $cutoff],
					);
				}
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
}
