<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Privacy;

use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\RetentionPruneResult;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;

/**
 * Product bundles and merchandising rules do not directly store personal data.
 * Cart selections and order snapshots cascade with their parent cart/order records.
 */
final readonly class EcommerceBundlesDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-bundles.catalog';

	#[\Override]
	public function getContributorKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceBundlesBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Product Bundles & Upsells';
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 60;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [];
	}

	#[\Override]
	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		return DataSubjectExportResult::empty(self::KEY, EcommerceBundlesBundle::PLUGIN_SLUG);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		return DataSubjectErasureResult::noData(self::KEY, EcommerceBundlesBundle::PLUGIN_SLUG);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, EcommerceBundlesBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
	}
}
