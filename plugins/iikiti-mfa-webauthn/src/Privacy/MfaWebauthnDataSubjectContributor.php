<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Privacy;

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

final readonly class MfaWebauthnDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-mfa-webauthn.credentials';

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
		return 'iikiti-mfa-webauthn';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'WebAuthn / Passkey MFA Credentials';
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
				categoryKey: 'revoked_webauthn_credentials',
				label: 'Revoked WebAuthn Credentials',
				description: 'Revoked FIDO2 / Passkey credential metadata.',
				defaultRetentionDays: 90,
				minRetentionDays: 7,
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
		// WebAuthn credentials are global to the User account; never export from a site-scoped DSAR.
		if (!$subject->hasUserId() || $context->siteId > 0) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-mfa-webauthn');
		}

		$table = $this->tableNames->resolve('webauthn_credentials');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, label, aaguid, last_used_at, revoked_at, created_at FROM %s WHERE user_id = :uid ORDER BY id ASC', $table),
			['uid' => $subject->userId],
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-mfa-webauthn',
			records: [] === $rows ? [] : ['webauthn_credentials_metadata' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		// WebAuthn credentials are global to the User account; never wipe on a site-scoped DSAR.
		if (!$subject->hasUserId() || $context->siteId > 0) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-mfa-webauthn');
		}

		$table = $this->tableNames->resolve('webauthn_credentials');
		$deleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE user_id = :uid', $table),
			['uid' => $subject->userId],
		);

		return 0 === $deleted ?
			DataSubjectErasureResult::noData(self::KEY, 'iikiti-mfa-webauthn') :
			new DataSubjectErasureResult(self::KEY, 'iikiti-mfa-webauthn', DataSubjectErasureOutcome::ERASED, $deleted);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('revoked_webauthn_credentials' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-mfa-webauthn', $categoryKey, 0, 0, $dryRun);
		}

		$table = $this->tableNames->resolve('webauthn_credentials');
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE revoked_at IS NOT NULL AND revoked_at < :cutoff', $table), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-mfa-webauthn', $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE revoked_at IS NOT NULL AND revoked_at < :cutoff', $table), $params);

		return new RetentionPruneResult(self::KEY, 'iikiti-mfa-webauthn', $categoryKey, $deleted, 0, false);
	}
}
