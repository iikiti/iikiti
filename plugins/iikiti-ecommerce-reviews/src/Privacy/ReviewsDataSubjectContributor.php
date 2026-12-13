<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Privacy;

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
use iikiti\Extension\EcommerceReviews\EcommerceReviewsBundle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ReviewsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-reviews.meta';

	public function __construct(
		private Connection $connection,
		#[Autowire('%kernel.secret%')]
		private string $appSecret,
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
		return EcommerceReviewsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Product Reviews & Ratings';
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 15;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'product_reviews',
				label: 'Product Reviews',
				description: 'Product review ratings and verified-buyer metadata.',
				defaultRetentionDays: 1095,
				minRetentionDays: 30,
				maxRetentionDays: 3650,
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
		$keys = $this->authorKeys($subject, $context->siteId);
		if ([] === $keys) {
			return DataSubjectExportResult::empty(self::KEY, EcommerceReviewsBundle::PLUGIN_SLUG);
		}

		$rows = $this->connection->fetchAllAssociative(
			'SELECT id, product_id, rating, title, verified_buyer, created_at FROM ecommerce_product_review_meta WHERE site_id = :siteId AND author_key = ANY(:keys)',
			['siteId' => $context->siteId, 'keys' => '{'.implode(',', $keys).'}'],
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceReviewsBundle::PLUGIN_SLUG,
			records: [] === $rows ? [] : ['product_reviews' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		$keys = $this->authorKeys($subject, $context->siteId);
		if ([] === $keys) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceReviewsBundle::PLUGIN_SLUG);
		}

		$deleted = (int) $this->connection->executeStatement(
			'DELETE FROM ecommerce_product_review_meta WHERE site_id = :siteId AND author_key = ANY(:keys)',
			['siteId' => $context->siteId, 'keys' => '{'.implode(',', $keys).'}'],
		);

		return 0 === $deleted
			? DataSubjectErasureResult::noData(self::KEY, EcommerceReviewsBundle::PLUGIN_SLUG)
			: new DataSubjectErasureResult(self::KEY, EcommerceReviewsBundle::PLUGIN_SLUG, DataSubjectErasureOutcome::ERASED, $deleted);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, EcommerceReviewsBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
	}

	/** @return list<string> */
	private function authorKeys(DataSubjectIdentifier $subject, int $siteId): array
	{
		$keys = [];
		if ($subject->hasUserId()) {
			$keys[] = hash_hmac('sha256', sprintf('u:%d:%d', $siteId, (int) $subject->userId), $this->appSecret);
		}
		if ($subject->hasEmail()) {
			$keys[] = hash_hmac('sha256', sprintf('e:%d:%s', $siteId, (string) $subject->email), $this->appSecret);
		}

		return $keys;
	}
}
