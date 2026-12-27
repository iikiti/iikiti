<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Privacy;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureOutcome;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\RetentionPruneResult;
use iikiti\Extension\Directory\Crypto\DirectoryKeyring;
use iikiti\Extension\Directory\DirectoryBundle;
use iikiti\Extension\Directory\Entity\DirectoryOwnerEditToken;
use iikiti\Extension\Directory\Entity\DirectorySubmissionLink;
use iikiti\Extension\Directory\Repository\DirectoryOwnerEditTokenRepository;
use iikiti\Extension\Directory\Repository\DirectorySubmissionLinkRepository;

final readonly class DirectoryDataSubjectContributor implements DataSubjectContributorInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private DirectorySubmissionLinkRepository $links,
		private DirectoryOwnerEditTokenRepository $tokens,
		private DirectoryKeyring $keyring,
	) {
	}

	public function getContributorKey(): string
	{
		return 'iikiti-directory.submissions';
	}

	public function getPluginSlug(): string
	{
		return DirectoryBundle::PLUGIN_SLUG;
	}

	public function getLabel(): string
	{
		return 'Directory Submissions & Owner-Edit Tokens';
	}

	public function getExecutionPriority(): int
	{
		return 0;
	}

	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'directory_submission_links',
				label: 'Directory Submission Links',
				description: 'Links between directory listings, form submissions, and hashed/encrypted submitter emails.',
			),
		];
	}

	public function exportSubjectData(DataSubjectIdentifier $subject, DataSubjectExportContext $context): DataSubjectExportResult
	{
		$rows = $this->findMatchingLinks($subject, $context->maxRecordsPerCategory);
		$records = array_map(static fn (DirectorySubmissionLink $l): array => [
			'id' => $l->getId(),
			'siteId' => $l->getSiteId(),
			'entryId' => $l->getEntryId(),
			'profileId' => $l->getProfileId(),
			'createdAt' => $l->getCreatedAt()->format(\DateTimeInterface::ATOM),
		], $rows);

		return new DataSubjectExportResult(
			contributorKey: $this->getContributorKey(),
			pluginSlug: $this->getPluginSlug(),
			records: ['directory_submission_links' => $records],
			recordCount: count($records),
		);
	}

	public function eraseSubjectData(DataSubjectIdentifier $subject, DataSubjectErasureContext $context): DataSubjectErasureResult
	{
		$rows = $this->findMatchingLinks($subject, 500);
		if ([] === $rows) {
			return DataSubjectErasureResult::noData($this->getContributorKey(), $this->getPluginSlug());
		}

		$entryIds = array_values(array_unique(array_map(static fn (DirectorySubmissionLink $l): int => $l->getEntryId(), $rows)));
		$activeTokens = $this->tokens->findBy(['siteId' => $subject->siteId, 'entryId' => $entryIds, 'revokedAt' => null]);
		foreach ($activeTokens as $tok) {
			$tok->revoke();
		}

		$count = 0;
		foreach ($rows as $link) {
			$link->setSubmitterEmailHash(null);
			$link->setSubmitterEmailKeyId(null);
			$link->setSubmitterEmailEncrypted(null);
			$link->setPendingEditPayload(null);
			++$count;
		}
		$this->entityManager->flush();

		return new DataSubjectErasureResult(
			contributorKey: $this->getContributorKey(),
			pluginSlug: $this->getPluginSlug(),
			outcome: DataSubjectErasureOutcome::ANONYMIZED,
			affectedCount: $count,
			details: ['tokensRevoked' => count($activeTokens)],
		);
	}

	public function pruneExpiredData(string $categoryKey, \DateTimeImmutable $cutoff, ?int $siteId, bool $dryRun): RetentionPruneResult
	{
		$table = $this->tableNames->resolve('directory_owner_edit_tokens');
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		$where = 'expires_at < :cutoff';
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$deleted = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);
		} else {
			$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);
		}

		return new RetentionPruneResult(
			contributorKey: $this->getContributorKey(),
			pluginSlug: $this->getPluginSlug(),
			categoryKey: $categoryKey,
			deletedCount: $deleted,
			dryRun: $dryRun,
		);
	}

	/** @return list<DirectorySubmissionLink> */
	private function findMatchingLinks(DataSubjectIdentifier $subject, int $limit): array
	{
		// Fail closed: never query across all tenants when site context is missing.
		if ($subject->siteId <= 0) {
			return [];
		}

		$merged = [];
		if (null !== $subject->email && '' !== trim($subject->email)) {
			$normalizedEmail = strtolower(trim($subject->email));
			$hashes = [hash('sha256', $normalizedEmail)];
			if ($this->keyring->isConfigured()) {
				foreach ($this->keyring->getKeyIds() as $keyId) {
					$hashes[] = hash_hmac('sha256', 'directory_email:'.$normalizedEmail, $this->keyring->getKey($keyId));
				}
			}
			$byEmail = $this->links->findBy(['siteId' => $subject->siteId, 'submitterEmailHash' => array_values(array_unique($hashes))], null, max(1, $limit));
			foreach ($byEmail as $link) {
				$merged[(int) $link->getId()] = $link;
			}
		}

		if (null !== $subject->userId && $subject->userId > 0) {
			$byUser = $this->links->findBy(['siteId' => $subject->siteId, 'submitterUserId' => $subject->userId], null, max(1, $limit));
			foreach ($byUser as $link) {
				$merged[(int) $link->getId()] = $link;
			}
		}

		return array_slice(array_values($merged), 0, max(1, $limit));
	}
}
