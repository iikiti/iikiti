<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Privacy;

use Doctrine\DBAL\ArrayParameterType;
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
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;
use iikiti\Extension\EcommerceLicensing\Entity\License;

final readonly class EcommerceLicensingDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-licensing.licenses';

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
		return EcommerceLicensingBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Software Licenses';
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 55;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'software_licenses',
				label: 'Software Licenses & Device Activations',
				description: 'License records, customer email, and device activation labels (never exports raw keys or hashes).',
				defaultRetentionDays: 365 * 3,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'contract',
				supportsHardDelete: false,
			),
		];
	}

	#[\Override]
	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		$match = $this->buildSubjectMatch($subject);
		if (null === $match) {
			return new DataSubjectExportResult(self::KEY, EcommerceLicensingBundle::PLUGIN_SLUG, []);
		}

		$licTable = $this->tableNames->resolve('ecommerce_licenses');
		$actTable = $this->tableNames->resolve('ecommerce_license_activations');

		$licenses = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, policy_id, order_id, key_last4, state, max_seats, active_seats_count, expires_at, issued_at, revoked_at, revocation_reason
				 FROM %s
				 WHERE site_id = :siteId AND %s
				 ORDER BY issued_at DESC',
				$licTable,
				$match['sql'],
			),
			['siteId' => $context->siteId, ...$match['params']],
		);

		$licenseIds = array_map(static fn (array $row): int => (int) $row['id'], $licenses);
		$activations = [];
		if ([] !== $licenseIds) {
			$activations = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT id, license_id, device_label, activated_at, last_heartbeat_at, deactivated_at, deactivated_by
					 FROM %s
					 WHERE site_id = :siteId AND license_id IN (:ids)
					 ORDER BY activated_at DESC',
					$actTable,
				),
				['siteId' => $context->siteId, 'ids' => $licenseIds],
				['ids' => ArrayParameterType::INTEGER],
			);
		}

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
			records: [
				'software_licenses' => $licenses,
				'license_activations' => $activations,
			],
			recordCount: count($licenses) + count($activations),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		$match = $this->buildSubjectMatch($subject);
		if (null === $match) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceLicensingBundle::PLUGIN_SLUG);
		}

		$licTable = $this->tableNames->resolve('ecommerce_licenses');
		$actTable = $this->tableNames->resolve('ecommerce_license_activations');

		$activeCount = (int) $this->connection->fetchOne(
			sprintf(
				'SELECT COUNT(*) FROM %s WHERE site_id = :siteId AND %s AND state IN (:active)',
				$licTable,
				$match['sql'],
			),
			[
				'siteId' => $context->siteId,
				...$match['params'],
				'active' => [License::STATE_ACTIVE, License::STATE_GRACE_PERIOD],
			],
			['active' => ArrayParameterType::STRING],
		);

		if ($activeCount > 0) {
			return new DataSubjectErasureResult(
				contributorKey: self::KEY,
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				outcome: DataSubjectErasureOutcome::RETAINED_LEGAL_HOLD,
				affectedCount: 0,
				retainedCount: $activeCount,
				legalHoldReason: 'Active software licenses must retain ownership details until expired or revoked.',
			);
		}

		$licenseIds = array_map(
			static fn (mixed $id): int => (int) $id,
			$this->connection->fetchFirstColumn(
				sprintf('SELECT id FROM %s WHERE site_id = :siteId AND %s', $licTable, $match['sql']),
				['siteId' => $context->siteId, ...$match['params']],
			),
		);

		if ([] === $licenseIds) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceLicensingBundle::PLUGIN_SLUG);
		}

		$this->connection->executeStatement(
			sprintf(
				'UPDATE %s SET ip_hash = NULL, user_agent = NULL, device_label = \'Redacted\' WHERE site_id = :siteId AND license_id IN (:ids)',
				$actTable,
			),
			['siteId' => $context->siteId, 'ids' => $licenseIds],
			['ids' => ArrayParameterType::INTEGER],
		);

		$affected = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s SET customer_email = 'redacted@deleted.invalid', user_id = NULL WHERE site_id = :siteId AND id IN (:ids)",
				$licTable,
			),
			['siteId' => $context->siteId, 'ids' => $licenseIds],
			['ids' => ArrayParameterType::INTEGER],
		);

		return new DataSubjectErasureResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
			outcome: DataSubjectErasureOutcome::ANONYMIZED,
			affectedCount: $affected,
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		$licTable = $this->tableNames->resolve('ecommerce_licenses');
		$siteSql = null !== $siteId && $siteId > 0 ? 'site_id = :siteId AND ' : '';
		$params = [
			'cutoff' => $cutoff->format('Y-m-d H:i:sP'),
			'terminal' => [License::STATE_EXPIRED, License::STATE_REVOKED],
		];
		if (null !== $siteId && $siteId > 0) {
			$params['siteId'] = $siteId;
		}
		$types = ['terminal' => ArrayParameterType::STRING];

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(
				sprintf("SELECT COUNT(*) FROM %s WHERE %sissued_at < :cutoff AND state IN (:terminal) AND customer_email <> 'redacted@deleted.invalid'", $licTable, $siteSql),
				$params,
				$types,
			);

			return new RetentionPruneResult(self::KEY, EcommerceLicensingBundle::PLUGIN_SLUG, $categoryKey, anonymizedCount: $count, dryRun: true);
		}

		$actTable = $this->tableNames->resolve('ecommerce_license_activations');
		$licenseIds = array_map(
			static fn (mixed $id): int => (int) $id,
			$this->connection->fetchFirstColumn(
				sprintf("SELECT id FROM %s WHERE %sissued_at < :cutoff AND state IN (:terminal) AND customer_email <> 'redacted@deleted.invalid'", $licTable, $siteSql),
				$params,
				$types,
			),
		);

		if ([] === $licenseIds) {
			return new RetentionPruneResult(self::KEY, EcommerceLicensingBundle::PLUGIN_SLUG, $categoryKey, anonymizedCount: 0, dryRun: false);
		}

		$this->connection->executeStatement(
			sprintf(
				"UPDATE %s SET ip_hash = NULL, user_agent = NULL, device_label = '[redacted]' WHERE %slicense_id IN (:ids)",
				$actTable,
				$siteSql,
			),
			[
				...((null !== $siteId && $siteId > 0) ? ['siteId' => $siteId] : []),
				'ids' => $licenseIds,
			],
			['ids' => ArrayParameterType::INTEGER],
		);

		$affected = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s SET customer_email = 'redacted@deleted.invalid', user_id = NULL WHERE %sid IN (:ids)",
				$licTable,
				$siteSql,
			),
			[
				...((null !== $siteId && $siteId > 0) ? ['siteId' => $siteId] : []),
				'ids' => $licenseIds,
			],
			['ids' => ArrayParameterType::INTEGER],
		);

		return new RetentionPruneResult(self::KEY, EcommerceLicensingBundle::PLUGIN_SLUG, $categoryKey, anonymizedCount: $affected, dryRun: false);
	}

	/**
	 * @return array{sql: string, params: array<string, int|string>}|null
	 */
	private function buildSubjectMatch(DataSubjectIdentifier $subject): ?array
	{
		$email = null !== $subject->email && '' !== trim($subject->email) ? trim($subject->email) : null;
		$userId = $subject->userId;

		if (null !== $email && null !== $userId) {
			return [
				'sql' => '(LOWER(customer_email) = LOWER(:email) OR user_id = :userId)',
				'params' => ['email' => $email, 'userId' => $userId],
			];
		}
		if (null !== $email) {
			return [
				'sql' => 'LOWER(customer_email) = LOWER(:email)',
				'params' => ['email' => $email],
			];
		}
		if (null !== $userId) {
			return [
				'sql' => 'user_id = :userId',
				'params' => ['userId' => $userId],
			];
		}

		return null;
	}
}
