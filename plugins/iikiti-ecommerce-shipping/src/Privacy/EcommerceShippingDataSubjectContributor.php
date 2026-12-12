<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Privacy;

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

final readonly class EcommerceShippingDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-shipping.shipments';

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
		return 'iikiti-ecommerce-shipping';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Shipments';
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
				categoryKey: 'ecommerce_shipments',
				label: 'Order Shipments & Tracking',
				description: 'Carrier codes and shipment tracking metadata associated with customer orders.',
				defaultRetentionDays: 730,
				minRetentionDays: 90,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'contract',
				supportsHardDelete: false,
				legalHoldDefault: true,
			),
		];
	}

	#[\Override]
	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-ecommerce-shipping');
		}

		$shipTable = $this->tableNames->resolve('ecommerce_shipments');
		$ordersTable = $this->tableNames->resolve('ecommerce_orders');
		$or = [];
		$params = [];
		if ($subject->hasUserId()) {
			$or[] = 'o.user_id = :uid';
			$params['uid'] = $subject->userId;
		}
		if ($subject->hasEmail()) {
			$or[] = 'LOWER(o.customer_email) = :email';
			$params['email'] = $subject->email;
		}
		$where = '('.implode(' OR ', $or).')';
		if ($context->siteId > 0) {
			$where .= ' AND s.site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT s.id, s.site_id, s.order_id, s.carrier_code, s.tracking_number, s.state, s.created_at
				 FROM %s s
				 INNER JOIN %s o ON o.id = s.order_id
				 WHERE %s ORDER BY s.id DESC LIMIT 1000',
				$shipTable,
				$ordersTable,
				$where,
			),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-ecommerce-shipping',
			records: [] === $rows ? [] : ['shipments' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		return new DataSubjectErasureResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-ecommerce-shipping',
			outcome: DataSubjectErasureOutcome::RETAINED_LEGAL_HOLD,
			legalHoldReason: 'Shipment tracking records are retained for fulfillment and carrier dispute obligations.',
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-shipping', $categoryKey, 0, 0, $dryRun);
	}
}
