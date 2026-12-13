<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Privacy;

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
use iikiti\Extension\EcommerceGiftCards\EcommerceGiftCardsBundle;

final readonly class GiftCardsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-gift-cards.records';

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
		return EcommerceGiftCardsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Gift Cards & Store Credit';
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
				categoryKey: 'gift_cards_and_credit',
				label: 'Gift Cards & Store Credit',
				description: 'Gift card recipient emails and store credit balances.',
				defaultRetentionDays: 2555,
				minRetentionDays: 365,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'contract',
				supportsHardDelete: false,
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
		if ($subject->hasEmail()) {
			$cards = $this->connection->fetchAllAssociative(
				'SELECT id, code_last4, currency_code, balance_minor, status, created_at FROM ecommerce_gift_cards WHERE site_id = :siteId AND LOWER(recipient_email) = :email',
				['siteId' => $context->siteId, 'email' => $subject->email],
			);
			if ([] !== $cards) {
				$records['gift_cards'] = $cards;
				$count += \count($cards);
			}
		}
		if ($subject->hasUserId()) {
			$accounts = $this->connection->fetchAllAssociative(
				'SELECT id, currency_code, balance_minor, updated_at FROM ecommerce_store_credit_accounts WHERE site_id = :siteId AND user_id = :userId',
				['siteId' => $context->siteId, 'userId' => $subject->userId],
			);
			if ([] !== $accounts) {
				$records['store_credit_accounts'] = $accounts;
				$count += \count($accounts);
			}
		}

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceGiftCardsBundle::PLUGIN_SLUG,
			records: $records,
			recordCount: $count,
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasEmail()) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceGiftCardsBundle::PLUGIN_SLUG);
		}

		$updated = (int) $this->connection->executeStatement(
			'UPDATE ecommerce_gift_cards SET recipient_email = NULL WHERE site_id = :siteId AND LOWER(recipient_email) = :email',
			['siteId' => $context->siteId, 'email' => $subject->email],
		);

		return 0 === $updated
			? DataSubjectErasureResult::noData(self::KEY, EcommerceGiftCardsBundle::PLUGIN_SLUG)
			: new DataSubjectErasureResult(self::KEY, EcommerceGiftCardsBundle::PLUGIN_SLUG, DataSubjectErasureOutcome::ANONYMIZED, $updated);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, EcommerceGiftCardsBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
	}
}
