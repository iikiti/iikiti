<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Privacy\DataSubjectContributorRegistry;
use iikiti\Extension\PrivacyDsar\Entity\DsarRetentionPolicy;
use iikiti\Extension\PrivacyDsar\Entity\DsarRetentionRun;
use iikiti\Extension\PrivacyDsar\Repository\DsarRetentionPolicyRepository;

/**
 * Evaluates configured retention policies across registered contributors,
 * purges expired DSAR export ZIP artifacts, and scrubs aged encrypted subject emails.
 */
final readonly class RetentionPolicyRunner
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private DataSubjectContributorRegistry $contributors,
		private DsarRetentionPolicyRepository $policies,
		private DsarExportPackageBuilder $packageBuilder,
		private PrivacyDsarSettings $settings,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function run(
		?int $siteId = null,
		?string $contributorFilter = null,
		bool $dryRun = false,
		string $triggerType = 'manual',
	): DsarRetentionRun {
		$resolvedSiteId = null !== $siteId && $siteId > 0 ? $siteId : 0;
		$run = new DsarRetentionRun($resolvedSiteId, $triggerType, $dryRun);
		$this->entityManager->persist($run);
		$this->entityManager->flush();

		$effectivePolicies = $this->resolveEffectivePolicies($resolvedSiteId);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$evaluated = 0;
		$totalDeleted = 0;
		$totalAnonymized = 0;
		$hasErrors = false;
		$summary = [];

		foreach ($effectivePolicies as $policy) {
			if (!$policy->isEnabled()) {
				continue;
			}
			if (null !== $contributorFilter && '' !== $contributorFilter && $policy->getContributorKey() !== $contributorFilter) {
				continue;
			}

			$contributor = $this->contributors->get($policy->getContributorKey());
			if (null === $contributor) {
				continue;
			}

			$descriptor = null;
			foreach ($contributor->getDataCategories() as $cat) {
				if ($cat->categoryKey === $policy->getCategoryKey()) {
					$descriptor = $cat;
					break;
				}
			}
			if (null === $descriptor) {
				continue;
			}

			$days = max($descriptor->minRetentionDays, min($descriptor->maxRetentionDays, $policy->getRetentionDays()));
			$cutoff = $now->modify(sprintf('-%d days', $days));
			++$evaluated;

			try {
				$result = $contributor->pruneExpiredData(
					$policy->getCategoryKey(),
					$cutoff,
					$resolvedSiteId > 0 ? $resolvedSiteId : null,
					$dryRun,
				);
				$totalDeleted += $result->deletedCount;
				$totalAnonymized += $result->anonymizedCount;
				$summary[] = [
					'contributorKey' => $result->contributorKey,
					'categoryKey' => $result->categoryKey,
					'retentionDays' => $days,
					'deletedCount' => $result->deletedCount,
					'anonymizedCount' => $result->anonymizedCount,
					'status' => 'ok',
				];
			} catch (\Throwable $e) {
				$hasErrors = true;
				$summary[] = [
					'contributorKey' => $policy->getContributorKey(),
					'categoryKey' => $policy->getCategoryKey(),
					'retentionDays' => $days,
					'status' => 'failed',
					'error' => $e::class,
				];
			}
		}

		$purgedExports = $this->purgeExpiredExports($dryRun, $resolvedSiteId);
		$scrubbedEmails = $this->scrubAgedRequestEmails($resolvedSiteId, $dryRun);
		$summary[] = [
			'contributorKey' => 'iikiti-privacy-dsar.internal',
			'categoryKey' => 'dsar_housekeeping',
			'purgedExports' => $purgedExports,
			'scrubbedEmails' => $scrubbedEmails,
			'status' => 'ok',
		];

		$run->complete($evaluated, $totalDeleted, $totalAnonymized, $summary, $hasErrors ? 'completed_with_errors' : 'completed');
		$this->entityManager->flush();

		if (!$dryRun && ($totalDeleted > 0 || $totalAnonymized > 0 || $purgedExports > 0 || $scrubbedEmails > 0)) {
			$this->auditRecorder->record(
				summary: sprintf(
					'Retention sweep evaluated %d policies: %d deleted, %d anonymized, %d expired exports purged',
					$evaluated,
					$totalDeleted,
					$totalAnonymized,
					$purgedExports,
				),
				action: 'dsar_retention_pruned',
				objectType: 'DsarRetentionRun',
				objectId: $run->getId(),
				details: [
					'site_id' => $resolvedSiteId,
					'trigger_type' => $triggerType,
					'policies_evaluated' => $evaluated,
					'total_deleted' => $totalDeleted,
					'total_anonymized' => $totalAnonymized,
					'purged_exports' => $purgedExports,
					'scrubbed_emails' => $scrubbedEmails,
				],
				siteId: $resolvedSiteId,
				actorType: 'system',
			);
		}

		return $run;
	}

	public function purgeExpiredExports(bool $dryRun = false, int $siteId = 0): int
	{
		$table = $this->tableNames->resolve('dsar_requests');
		$where = 'export_artifact_path IS NOT NULL AND export_expires_at IS NOT NULL AND export_expires_at < NOW()';
		$params = [];
		if ($siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, request_uuid, export_artifact_path FROM %s WHERE %s', $table, $where),
			$params,
		);

		if ($dryRun) {
			return \count($rows);
		}

		$purged = 0;
		foreach ($rows as $row) {
			$path = \is_string($row['export_artifact_path']) ? $row['export_artifact_path'] : null;
			$this->packageBuilder->deleteArtifact($path);
			$this->connection->executeStatement(
				sprintf(
					'UPDATE %s SET export_artifact_path = NULL, export_download_token_hash = NULL, updated_at = NOW() WHERE id = :id',
					$table,
				),
				['id' => (int) $row['id']],
			);
			++$purged;
		}

		if ($purged > 0) {
			$this->auditRecorder->record(
				summary: sprintf('Purged %d expired DSAR export package(s)', $purged),
				action: 'dsar_export_purged',
				objectType: 'DsarRequest',
				details: ['purged_count' => $purged, 'site_id' => $siteId],
				siteId: $siteId,
				actorType: 'system',
			);
		}

		return $purged;
	}

	private function scrubAgedRequestEmails(int $siteId, bool $dryRun): int
	{
		$days = $this->settings->getScrubRequestEmailAfterDays($siteId > 0 ? $siteId : null);
		$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('-%d days', $days));
		$table = $this->tableNames->resolve('dsar_requests');
		$where = '(subject_email_encrypted IS NOT NULL OR requester_note IS NOT NULL) AND completed_at IS NOT NULL AND completed_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if ($siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			return (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);
		}

		return (int) $this->connection->executeStatement(
			sprintf(
				'UPDATE %s SET subject_email_encrypted = NULL, subject_email_key_id = NULL, requester_note = NULL, updated_at = NOW() WHERE %s',
				$table,
				$where,
			),
			$params,
		);
	}

	/**
	 * @return list<DsarRetentionPolicy>
	 */
	private function resolveEffectivePolicies(int $siteId): array
	{
		$global = $this->policies->findForSite(0);
		if (0 === $siteId) {
			return $global;
		}

		$byKey = [];
		foreach ($global as $p) {
			$byKey[$p->getContributorKey().'|'.$p->getCategoryKey()] = $p;
		}
		foreach ($this->policies->findForSite($siteId) as $override) {
			$byKey[$override->getContributorKey().'|'.$override->getCategoryKey()] = $override;
		}

		return array_values($byKey);
	}
}
