<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Privacy;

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
use iikiti\Extension\EcommerceWishlists\EcommerceWishlistsBundle;

final readonly class WishlistsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-wishlists.records';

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
		return EcommerceWishlistsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Wishlists & Back-in-Stock Subscriptions';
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
				categoryKey: 'wishlists_and_alerts',
				label: 'Wishlists & Back-in-Stock Alerts',
				description: 'Saved customer wishlists and back-in-stock notification subscriptions.',
				defaultRetentionDays: 365,
				minRetentionDays: 30,
				maxRetentionDays: 1825,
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
		$records = [];
		$count = 0;
		if ($subject->hasUserId()) {
			$lists = $this->connection->fetchAllAssociative(
				'SELECT id, name, is_public, created_at FROM ecommerce_wishlists WHERE site_id = :siteId AND user_id = :userId',
				['siteId' => $context->siteId, 'userId' => $subject->userId],
			);
			if ([] !== $lists) {
				$records['wishlists'] = $lists;
				$count += \count($lists);
			}
		}
		if ($subject->hasEmail()) {
			$subs = $this->connection->fetchAllAssociative(
				'SELECT id, variant_id, status, created_at FROM ecommerce_back_in_stock_subscriptions WHERE site_id = :siteId AND LOWER(customer_email) = :email',
				['siteId' => $context->siteId, 'email' => $subject->email],
			);
			if ([] !== $subs) {
				$records['back_in_stock_subscriptions'] = $subs;
				$count += \count($subs);
			}
		}

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceWishlistsBundle::PLUGIN_SLUG,
			records: $records,
			recordCount: $count,
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		$deleted = 0;
		if ($subject->hasUserId()) {
			$deleted += (int) $this->connection->executeStatement(
				'DELETE FROM ecommerce_wishlists WHERE site_id = :siteId AND user_id = :userId',
				['siteId' => $context->siteId, 'userId' => $subject->userId],
			);
		}
		if ($subject->hasEmail() || $subject->hasUserId()) {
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
			$deleted += (int) $this->connection->executeStatement(
				sprintf('DELETE FROM ecommerce_back_in_stock_subscriptions WHERE site_id = :siteId AND (%s)', implode(' OR ', $conditions)),
				$params,
			);
		}

		return 0 === $deleted ?
			DataSubjectErasureResult::noData(self::KEY, EcommerceWishlistsBundle::PLUGIN_SLUG) :
			new DataSubjectErasureResult(self::KEY, EcommerceWishlistsBundle::PLUGIN_SLUG, DataSubjectErasureOutcome::ERASED, $deleted);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, EcommerceWishlistsBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
	}
}
