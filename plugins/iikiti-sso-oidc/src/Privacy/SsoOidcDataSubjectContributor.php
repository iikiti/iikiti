<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Privacy;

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

final readonly class SsoOidcDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-sso-oidc.identities';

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
		return 'iikiti-sso-oidc';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'SSO OIDC / SAML User Identities';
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
				categoryKey: 'sso_replay_assertions',
				label: 'SSO Replay Protection Assertions',
				description: 'Expired SAML AssertionID / OIDC jti replay protection hashes.',
				defaultRetentionDays: 7,
				minRetentionDays: 1,
				maxRetentionDays: 90,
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
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-sso-oidc');
		}

		$idTable = $this->tableNames->resolve('sso_user_identities');
		$provTable = $this->tableNames->resolve('sso_providers');
		$or = [];
		$params = [];
		if ($subject->hasUserId()) {
			$or[] = 'i.user_id = :uid';
			$params['uid'] = $subject->userId;
		}
		if ($subject->hasEmail()) {
			$or[] = 'LOWER(i.external_email) = :email';
			$params['email'] = $subject->email;
		}
		$where = '('.implode(' OR ', $or).')';
		if ($context->siteId > 0) {
			$where .= ' AND p.site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT i.id, i.provider_id, i.external_subject, i.external_email, i.last_login_at
				 FROM %s i
				 INNER JOIN %s p ON p.id = i.provider_id
				 WHERE %s ORDER BY i.id ASC',
				$idTable,
				$provTable,
				$where,
			),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-sso-oidc',
			records: [] === $rows ? [] : ['sso_identities' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-sso-oidc');
		}

		$idTable = $this->tableNames->resolve('sso_user_identities');
		$provTable = $this->tableNames->resolve('sso_providers');
		$or = [];
		$params = [];
		if ($subject->hasUserId()) {
			$or[] = 'user_id = :uid';
			$params['uid'] = $subject->userId;
		}
		if ($subject->hasEmail()) {
			$or[] = 'LOWER(external_email) = :email';
			$params['email'] = $subject->email;
		}
		$where = '('.implode(' OR ', $or).')';
		if ($context->siteId > 0) {
			$where .= sprintf(' AND provider_id IN (SELECT id FROM %s WHERE site_id = :siteId)', $provTable);
			$params['siteId'] = $context->siteId;
		}

		$deleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE %s', $idTable, $where),
			$params,
		);

		return 0 === $deleted ?
			DataSubjectErasureResult::noData(self::KEY, 'iikiti-sso-oidc') :
			new DataSubjectErasureResult(self::KEY, 'iikiti-sso-oidc', DataSubjectErasureOutcome::ERASED, $deleted);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('sso_replay_assertions' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-sso-oidc', $categoryKey, 0, 0, $dryRun);
		}

		$table = $this->tableNames->resolve('sso_replay_assertions');
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE expires_at < :cutoff', $table), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-sso-oidc', $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE expires_at < :cutoff', $table), $params);

		return new RetentionPruneResult(self::KEY, 'iikiti-sso-oidc', $categoryKey, $deleted, 0, false);
	}
}
