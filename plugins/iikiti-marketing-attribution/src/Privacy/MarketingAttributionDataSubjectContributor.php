<?php

declare(strict_types=1);

namespace iikiti\Extension\MarketingAttribution\Privacy;

use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\RetentionAction;
use iikiti\CMS\Privacy\RetentionPruneResult;

/**
 * Declares marketing attribution processing metadata for RoPA inventory.
 * Attribution parameters are stored client-side (consent-gated) and attached to
 * downstream form_submissions.meta_json (scrubbed by iikiti-forms).
 */
final readonly class MarketingAttributionDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-marketing-attribution.attribution';

	#[\Override]
	public function getContributorKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-marketing-attribution';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Marketing Attribution Parameters';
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
				categoryKey: 'attribution_metadata',
				label: 'Marketing Attribution (UTMs & Click IDs)',
				description: 'Consent-gated client-side attribution cookies and downstream form submission metadata.',
				defaultRetentionDays: 90,
				minRetentionDays: 1,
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
		return DataSubjectExportResult::empty(
			self::KEY,
			'iikiti-marketing-attribution',
			['Attribution parameters are stored client-side (consent-gated) and exported/scrubbed via downstream form submissions.'],
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		return DataSubjectErasureResult::noData(self::KEY, 'iikiti-marketing-attribution');
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, 'iikiti-marketing-attribution', $categoryKey, 0, 0, $dryRun);
	}
}
