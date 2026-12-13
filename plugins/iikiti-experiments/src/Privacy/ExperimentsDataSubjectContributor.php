<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Privacy;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\RetentionAction;
use iikiti\CMS\Privacy\RetentionPruneResult;
use iikiti\Extension\Experiments\ExperimentsBundle;

final readonly class ExperimentsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-experiments.telemetry';

	public function __construct(
		private Connection $connection,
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
		return ExperimentsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'A/B Experiments & Personalization Telemetry';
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
				categoryKey: 'experiment_rollups',
				label: 'Aggregate Experiment Rollups',
				description: 'Daily aggregate exposure and conversion counters (contains no raw visitor PII).',
				defaultRetentionDays: 365,
				minRetentionDays: 30,
				maxRetentionDays: 1095,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'consent',
				supportsHardDelete: true,
				legalHoldDefault: false,
			),
			new DataSubjectCategoryDescriptor(
				categoryKey: 'experiment_dedup_hashes',
				label: 'Ephemeral Experiment Deduplication Hashes',
				description: 'Short-lived HMAC-SHA256 deduplication digests preventing duplicate exposure/conversion counts.',
				defaultRetentionDays: 2,
				minRetentionDays: 1,
				maxRetentionDays: 7,
				defaultAction: RetentionAction::DELETE,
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
		return DataSubjectExportResult::empty(
			self::KEY,
			ExperimentsBundle::PLUGIN_SLUG,
			['Experiment metrics are stored as aggregate daily rollups and one-way HMAC deduplication digests with no raw visitor PII.'],
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		return DataSubjectErasureResult::noData(self::KEY, ExperimentsBundle::PLUGIN_SLUG);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		$schema = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $schema ? $schema.'.'.$t : $t;

		if ('experiment_rollups' === $categoryKey) {
			$table = $q('experiment_daily_rollups');
			$sqlWhere = 'bucket_date < :cutoff'.(null !== $siteId ? ' AND site_id = :siteId' : '');
			$params = ['cutoff' => $cutoff->format('Y-m-d')];
			if (null !== $siteId) {
				$params['siteId'] = $siteId;
			}
			$matched = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $sqlWhere), $params);
			$affected = $dryRun ? 0 : (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $sqlWhere), $params);

			return new RetentionPruneResult(self::KEY, ExperimentsBundle::PLUGIN_SLUG, $categoryKey, $matched, $affected, $dryRun);
		}

		if ('experiment_dedup_hashes' === $categoryKey) {
			$table = $q('experiment_event_dedup');
			$sqlWhere = 'expires_at < LEAST(:cutoff::timestamptz, NOW())'.(null !== $siteId ? ' AND site_id = :siteId' : '');
			$params = ['cutoff' => $cutoff->format(\DateTimeInterface::ATOM)];
			if (null !== $siteId) {
				$params['siteId'] = $siteId;
			}
			$matched = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $sqlWhere), $params);
			$affected = $dryRun ? 0 : (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $sqlWhere), $params);

			return new RetentionPruneResult(self::KEY, ExperimentsBundle::PLUGIN_SLUG, $categoryKey, $matched, $affected, $dryRun);
		}

		return new RetentionPruneResult(self::KEY, ExperimentsBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
	}
}
