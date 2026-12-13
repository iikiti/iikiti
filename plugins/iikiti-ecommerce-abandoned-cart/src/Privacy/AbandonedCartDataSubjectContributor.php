<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Privacy;

use Doctrine\DBAL\Connection;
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
use iikiti\Extension\EcommerceAbandonedCart\EcommerceAbandonedCartBundle;

final readonly class AbandonedCartDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-abandoned-cart.recoveries';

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
		return EcommerceAbandonedCartBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Abandoned Cart Recoveries';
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
				categoryKey: 'abandoned_cart_recoveries',
				label: 'Abandoned Cart Recoveries',
				description: 'Consented abandoned cart recovery records and reminder state.',
				defaultRetentionDays: 90,
				minRetentionDays: 7,
				maxRetentionDays: 365,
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
		if (!$subject->hasEmail() && !$subject->hasUserId()) {
			return DataSubjectExportResult::empty(self::KEY, EcommerceAbandonedCartBundle::PLUGIN_SLUG);
		}

		$conditions = [];
		$params = ['siteId' => $context->siteId];
		if ($subject->hasEmail()) {
			$conditions[] = 'LOWER(customer_email) = LOWER(:email)';
			$params['email'] = $subject->email;
		}
		if ($subject->hasUserId()) {
			$conditions[] = 'user_id = :userId';
			$params['userId'] = $subject->userId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, cart_id, status, consent_granted, created_at FROM ecommerce_abandoned_cart_recoveries WHERE site_id = :siteId AND (%s)', implode(' OR ', $conditions)),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceAbandonedCartBundle::PLUGIN_SLUG,
			records: [] === $rows ? [] : ['abandoned_cart_recoveries' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasEmail() && !$subject->hasUserId()) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceAbandonedCartBundle::PLUGIN_SLUG);
		}

		$conditions = [];
		$params = ['siteId' => $context->siteId];
		if ($subject->hasEmail()) {
			$conditions[] = 'LOWER(customer_email) = LOWER(:email)';
			$params['email'] = $subject->email;
		}
		if ($subject->hasUserId()) {
			$conditions[] = 'user_id = :userId';
			$params['userId'] = $subject->userId;
		}

		$deleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM ecommerce_abandoned_cart_recoveries WHERE site_id = :siteId AND (%s)', implode(' OR ', $conditions)),
			$params,
		);

		return 0 === $deleted
			? DataSubjectErasureResult::noData(self::KEY, EcommerceAbandonedCartBundle::PLUGIN_SLUG)
			: new DataSubjectErasureResult(self::KEY, EcommerceAbandonedCartBundle::PLUGIN_SLUG, DataSubjectErasureOutcome::ERASED, $deleted);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('abandoned_cart_recoveries' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, EcommerceAbandonedCartBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
		}
		$where = 'created_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}
		if ($dryRun) {
			$count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ecommerce_abandoned_cart_recoveries WHERE '.$where, $params);

			return new RetentionPruneResult(self::KEY, EcommerceAbandonedCartBundle::PLUGIN_SLUG, $categoryKey, $count, 0, true);
		}
		$deleted = (int) $this->connection->executeStatement('DELETE FROM ecommerce_abandoned_cart_recoveries WHERE '.$where, $params);

		return new RetentionPruneResult(self::KEY, EcommerceAbandonedCartBundle::PLUGIN_SLUG, $categoryKey, $deleted, 0, false);
	}
}
