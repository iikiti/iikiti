<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Privacy;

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
use iikiti\Extension\EcommerceShippingCarriers\EcommerceShippingCarriersBundle;
use iikiti\Extension\EcommerceShippingCarriers\Service\ShippingLabelStorage;

final readonly class ShippingCarriersDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-shipping-carriers.labels';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ShippingLabelStorage $labelStorage,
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
		return EcommerceShippingCarriersBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Shipping Labels & Tracking';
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
				categoryKey: 'shipping_labels',
				label: 'Shipping Labels & Carrier Tracking',
				description: 'Carrier tracking numbers and shipping label metadata linked to orders.',
				defaultRetentionDays: 90,
				minRetentionDays: 30,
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
		[$where, $params] = $this->buildOrderSubjectFilter($subject, $context->siteId, 'l');
		if (null === $where) {
			return DataSubjectExportResult::empty(self::KEY, EcommerceShippingCarriersBundle::PLUGIN_SLUG);
		}
		$labelsTable = $this->tableNames->resolve('ecommerce_shipping_labels');
		$ordersTable = $this->tableNames->resolve('ecommerce_orders');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT l.carrier_code, l.service_code, l.tracking_number, l.state, l.purchased_at FROM %s l INNER JOIN %s o ON o.id = l.order_id WHERE %s ORDER BY l.id DESC', $labelsTable, $ordersTable, $where),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceShippingCarriersBundle::PLUGIN_SLUG,
			records: [] === $rows ? [] : ['shipping_labels' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		[$where, $params] = $this->buildOrderSubjectFilter($subject, $context->siteId, 'l');
		if (null === $where) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceShippingCarriersBundle::PLUGIN_SLUG);
		}
		$labelsTable = $this->tableNames->resolve('ecommerce_shipping_labels');
		$ordersTable = $this->tableNames->resolve('ecommerce_orders');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT l.id, l.storage_path FROM %s l INNER JOIN %s o ON o.id = l.order_id WHERE %s', $labelsTable, $ordersTable, $where),
			$params,
		);
		foreach ($rows as $row) {
			if (is_string($row['storage_path'] ?? null) && '' !== $row['storage_path']) {
				$this->labelStorage->delete($row['storage_path']);
			}
		}

		$updated = (int) $this->connection->executeStatement(
			sprintf('UPDATE %s l SET tracking_number = NULL, storage_path = NULL, sha256_hash = NULL FROM %s o WHERE o.id = l.order_id AND %s', $labelsTable, $ordersTable, $where),
			$params,
		);

		return 0 === $updated ?
			DataSubjectErasureResult::noData(self::KEY, EcommerceShippingCarriersBundle::PLUGIN_SLUG) :
			new DataSubjectErasureResult(self::KEY, EcommerceShippingCarriersBundle::PLUGIN_SLUG, DataSubjectErasureOutcome::ANONYMIZED, $updated);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		$labelsTable = $this->tableNames->resolve('ecommerce_shipping_labels');
		$where = 'storage_path IS NOT NULL AND (expires_at IS NOT NULL AND expires_at < :cutoff)';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:s')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, storage_path FROM %s WHERE %s', $labelsTable, $where),
			$params,
		);
		$count = \count($rows);
		if ($dryRun || 0 === $count) {
			return new RetentionPruneResult(self::KEY, EcommerceShippingCarriersBundle::PLUGIN_SLUG, $categoryKey, $count, 0, $dryRun);
		}
		foreach ($rows as $row) {
			if (is_string($row['storage_path'] ?? null) && '' !== $row['storage_path']) {
				$this->labelStorage->delete($row['storage_path']);
			}
		}
		$pruned = (int) $this->connection->executeStatement(
			sprintf('UPDATE %s SET storage_path = NULL, sha256_hash = NULL WHERE %s', $labelsTable, $where),
			$params,
		);

		return new RetentionPruneResult(self::KEY, EcommerceShippingCarriersBundle::PLUGIN_SLUG, $categoryKey, $count, $pruned, false);
	}

	/**
	 * @return array{0: string|null, 1: array<string, mixed>}
	 */
	private function buildOrderSubjectFilter(DataSubjectIdentifier $subject, int $siteId, string $alias): array
	{
		$clauses = [];
		$params = [];
		if ($subject->hasUserId()) {
			$clauses[] = 'o.user_id = :uid';
			$params['uid'] = $subject->userId;
		}
		if (null !== $subject->email && '' !== trim($subject->email)) {
			$clauses[] = 'LOWER(o.customer_email) = :email';
			$params['email'] = strtolower(trim($subject->email));
		}
		if ([] === $clauses) {
			return [null, []];
		}
		$where = '('.implode(' OR ', $clauses).')';
		if ($siteId > 0) {
			$where .= sprintf(' AND %s.site_id = :siteId', $alias);
			$params['siteId'] = $siteId;
		}

		return [$where, $params];
	}
}
