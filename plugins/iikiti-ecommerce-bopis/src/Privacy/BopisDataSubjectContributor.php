<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Privacy;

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
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;
use iikiti\Extension\EcommerceBopis\Entity\PickupOrder;

final readonly class BopisDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-bopis.pickups';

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
		return EcommerceBopisBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce BOPIS Pickup Orders';
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 50;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'bopis_pickups',
				label: 'In-Store Pickup Orders',
				description: 'Pickup contact name, email, and pickup window history for BOPIS orders.',
				defaultRetentionDays: 365 * 2,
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
		$email = $subject->email;
		if (null === $email || '' === trim($email)) {
			return new DataSubjectExportResult(self::KEY, EcommerceBopisBundle::PLUGIN_SLUG, []);
		}

		$table = $this->tableNames->resolve('ecommerce_bopis_pickups');
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, order_number, business_location_id, state, pickup_window_start, pickup_window_end, pickup_person_name, pickup_person_email, ready_at, picked_up_at, created_at
				 FROM %s
				 WHERE site_id = :siteId AND LOWER(pickup_person_email) = LOWER(:email)
				 ORDER BY created_at DESC',
				$table,
			),
			['siteId' => $context->siteId, 'email' => trim($email)],
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
			records: ['bopis_pickups' => $rows],
			recordCount: count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		$email = $subject->email;
		if (null === $email || '' === trim($email)) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceBopisBundle::PLUGIN_SLUG);
		}

		$table = $this->tableNames->resolve('ecommerce_bopis_pickups');
		$activeCount = (int) $this->connection->fetchOne(
			sprintf(
				'SELECT COUNT(*) FROM %s WHERE site_id = :siteId AND LOWER(pickup_person_email) = LOWER(:email) AND state IN (:active)',
				$table,
			),
			[
				'siteId' => $context->siteId,
				'email' => trim($email),
				'active' => [PickupOrder::STATE_PENDING, PickupOrder::STATE_PREPARING, PickupOrder::STATE_READY_FOR_PICKUP],
			],
			['active' => ArrayParameterType::STRING],
		);

		if ($activeCount > 0) {
			return new DataSubjectErasureResult(
				contributorKey: self::KEY,
				pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
				outcome: DataSubjectErasureOutcome::RETAINED_LEGAL_HOLD,
				affectedCount: 0,
				retainedCount: $activeCount,
				legalHoldReason: 'Active pickup orders must retain contact details until fulfilled or expired.',
			);
		}

		$affected = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s
				 SET pickup_person_name = NULL, pickup_person_email = 'redacted@deleted.invalid'
				 WHERE site_id = :siteId AND LOWER(pickup_person_email) = LOWER(:email)",
				$table,
			),
			['siteId' => $context->siteId, 'email' => trim($email)],
		);

		if (0 === $affected) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceBopisBundle::PLUGIN_SLUG);
		}

		return new DataSubjectErasureResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceBopisBundle::PLUGIN_SLUG,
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
		$table = $this->tableNames->resolve('ecommerce_bopis_pickups');
		$siteSql = null !== $siteId && $siteId > 0 ? 'site_id = :siteId AND ' : '';
		$params = [
			'cutoff' => $cutoff->format('Y-m-d H:i:sP'),
			'terminal' => [PickupOrder::STATE_PICKED_UP, PickupOrder::STATE_EXPIRED, PickupOrder::STATE_CANCELLED],
		];
		if (null !== $siteId && $siteId > 0) {
			$params['siteId'] = $siteId;
		}
		$types = ['terminal' => ArrayParameterType::STRING];

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(
				sprintf("SELECT COUNT(*) FROM %s WHERE %screated_at < :cutoff AND state IN (:terminal) AND pickup_person_email <> 'redacted@deleted.invalid'", $table, $siteSql),
				$params,
				$types,
			);

			return new RetentionPruneResult(self::KEY, EcommerceBopisBundle::PLUGIN_SLUG, $categoryKey, anonymizedCount: $count, dryRun: true);
		}

		$affected = (int) $this->connection->executeStatement(
			sprintf("UPDATE %s SET pickup_person_name = NULL, pickup_person_email = 'redacted@deleted.invalid' WHERE %screated_at < :cutoff AND state IN (:terminal) AND pickup_person_email <> 'redacted@deleted.invalid'", $table, $siteSql),
			$params,
			$types,
		);

		return new RetentionPruneResult(self::KEY, EcommerceBopisBundle::PLUGIN_SLUG, $categoryKey, anonymizedCount: $affected, dryRun: false);
	}
}
