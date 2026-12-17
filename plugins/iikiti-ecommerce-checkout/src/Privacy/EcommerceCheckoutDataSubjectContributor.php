<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Privacy;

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

final readonly class EcommerceCheckoutDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-checkout.orders';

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
		return 'iikiti-ecommerce-checkout';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Orders, Carts & Returns';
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
				categoryKey: 'ecommerce_orders',
				label: 'Orders & Return Requests',
				description: 'Customer orders, line items, refunds, and return requests (accounting records retained with PII anonymized).',
				defaultRetentionDays: 2555,
				minRetentionDays: 365,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'legal_obligation',
				supportsHardDelete: false,
				legalHoldDefault: true,
			),
			new DataSubjectCategoryDescriptor(
				categoryKey: 'ecommerce_carts',
				label: 'Shopping Carts',
				description: 'Active and abandoned customer shopping carts.',
				defaultRetentionDays: 30,
				minRetentionDays: 1,
				maxRetentionDays: 365,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'contract',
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
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-ecommerce-checkout');
		}

		$ordersTable = $this->tableNames->resolve('ecommerce_orders');
		[$where, $params] = $this->buildOrderMatch($subject, $context->siteId);

		$orders = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, order_number, customer_email, total_minor, currency_code, state, created_at FROM %s WHERE %s ORDER BY id DESC LIMIT 1000', $ordersTable, $where),
			$params,
		);

		$orderIds = array_map(static fn (array $r): int => (int) $r['id'], $orders);
		$returns = [];
		if ([] !== $orderIds) {
			$returnsTable = $this->tableNames->resolve('ecommerce_return_requests');
			$returns = $this->connection->fetchAllAssociative(
				sprintf('SELECT id, order_id, state, reason, created_at FROM %s WHERE order_id IN (:ids)', $returnsTable),
				['ids' => $orderIds],
				['ids' => ArrayParameterType::INTEGER],
			);
		}

		$carts = [];
		$addresses = [];
		if ($subject->hasUserId()) {
			$cartsTable = $this->tableNames->resolve('ecommerce_carts');
			$cWhere = 'user_id = :uid';
			$cParams = ['uid' => $subject->userId];
			if ($context->siteId > 0) {
				$cWhere .= ' AND site_id = :siteId';
				$cParams['siteId'] = $context->siteId;
			}
			$carts = $this->connection->fetchAllAssociative(
				sprintf('SELECT id, site_id, currency_code, expires_at, updated_at FROM %s WHERE %s ORDER BY id DESC LIMIT 100', $cartsTable, $cWhere),
				$cParams,
			);
			$addrTable = $this->tableNames->resolve('ecommerce_customer_addresses');
			$addresses = $this->connection->fetchAllAssociative(
				sprintf('SELECT id, site_id, label, recipient_name, company, line1, line2, city, region, postal_code, country_code, phone, is_default_shipping, is_default_billing, created_at FROM %s WHERE %s ORDER BY id DESC LIMIT 100', $addrTable, $cWhere),
				$cParams,
			);
		}

		$total = \count($orders) + \count($returns) + \count($carts) + \count($addresses);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-ecommerce-checkout',
			records: 0 === $total ? [] : [
				'orders' => $orders,
				'return_requests' => $returns,
				'carts' => $carts,
				'customer_addresses' => $addresses,
			],
			recordCount: $total,
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-ecommerce-checkout');
		}

		$affected = 0;
		$retained = 0;

		if ($subject->hasUserId()) {
			$cartsTable = $this->tableNames->resolve('ecommerce_carts');
			$cWhere = 'user_id = :uid';
			$cParams = ['uid' => $subject->userId];
			if ($context->siteId > 0) {
				$cWhere .= ' AND site_id = :siteId';
				$cParams['siteId'] = $context->siteId;
			}
			$affected += (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $cartsTable, $cWhere), $cParams);

			$entTable = $this->tableNames->resolve('ecommerce_digital_entitlements');
			$affected += (int) $this->connection->executeStatement(sprintf('UPDATE %s SET user_id = NULL WHERE %s', $entTable, $cWhere), $cParams);

			$addrTable = $this->tableNames->resolve('ecommerce_customer_addresses');
			$affected += (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $addrTable, $cWhere), $cParams);
		}

		$ordersTable = $this->tableNames->resolve('ecommerce_orders');
		[$where, $params] = $this->buildOrderMatch($subject, $context->siteId);
		$orderIds = array_map(
			static fn (mixed $v): int => (int) $v,
			$this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE %s', $ordersTable, $where), $params),
		);

		if ([] !== $orderIds) {
			$anonymizedOrders = (int) $this->connection->executeStatement(
				sprintf(
					"UPDATE %s
					 SET customer_email = CONCAT('redacted-', id, '@anonymized.invalid'),
					     user_id = NULL,
					     guest_access_token_hash = NULL
					 WHERE id IN (:ids)",
					$ordersTable,
				),
				['ids' => $orderIds],
				['ids' => ArrayParameterType::INTEGER],
			);
			$returnsTable = $this->tableNames->resolve('ecommerce_return_requests');
			$this->connection->executeStatement(
				sprintf("UPDATE %s SET reason = '[redacted]' WHERE order_id IN (:ids)", $returnsTable),
				['ids' => $orderIds],
				['ids' => ArrayParameterType::INTEGER],
			);
			$affected += $anonymizedOrders;
			$retained += $anonymizedOrders;
		}

		if (0 === $affected) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-ecommerce-checkout');
		}

		return new DataSubjectErasureResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-ecommerce-checkout',
			outcome: $retained > 0 ? DataSubjectErasureOutcome::ANONYMIZED : DataSubjectErasureOutcome::ERASED,
			affectedCount: $affected,
			retainedCount: $retained,
			legalHoldReason: $retained > 0 ? 'Order accounting rows retained for statutory financial/tax obligations with customer PII anonymized.' : null,
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('ecommerce_carts' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-checkout', $categoryKey, 0, 0, $dryRun);
		}

		$cartsTable = $this->tableNames->resolve('ecommerce_carts');
		$where = 'expires_at IS NOT NULL AND expires_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $cartsTable, $where), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-checkout', $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $cartsTable, $where), $params);

		return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-checkout', $categoryKey, $deleted, 0, false);
	}

	/**
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function buildOrderMatch(DataSubjectIdentifier $subject, int $siteId): array
	{
		$or = [];
		$params = [];
		if ($subject->hasUserId()) {
			$or[] = 'user_id = :uid';
			$params['uid'] = $subject->userId;
		}
		if ($subject->hasEmail()) {
			$or[] = 'LOWER(customer_email) = :email';
			$params['email'] = $subject->email;
		}
		$where = '('.implode(' OR ', $or).')';
		if ($siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		return [$where, $params];
	}
}
