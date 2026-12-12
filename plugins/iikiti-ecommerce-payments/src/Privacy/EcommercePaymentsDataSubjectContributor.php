<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Privacy;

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

final readonly class EcommercePaymentsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-payments.transactions';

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
		return 'iikiti-ecommerce-payments';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Payment Transactions & Webhooks';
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
				categoryKey: 'payment_webhook_events',
				label: 'Payment Gateway Webhook Events',
				description: 'Idempotency log of payment gateway webhook notifications.',
				defaultRetentionDays: 90,
				minRetentionDays: 14,
				maxRetentionDays: 730,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'legal_obligation',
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
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-ecommerce-payments');
		}

		$txTable = $this->tableNames->resolve('ecommerce_payment_transactions');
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
			$where .= ' AND t.site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT t.id, t.site_id, t.order_id, t.gateway_code, t.amount_minor, t.refunded_minor, t.currency_code, t.state, t.created_at
				 FROM %s t
				 INNER JOIN %s o ON o.id = t.order_id
				 WHERE %s ORDER BY t.id DESC LIMIT 1000',
				$txTable,
				$ordersTable,
				$where,
			),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-ecommerce-payments',
			records: [] === $rows ? [] : ['payment_transactions' => $rows],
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
			pluginSlug: 'iikiti-ecommerce-payments',
			outcome: DataSubjectErasureOutcome::RETAINED_LEGAL_HOLD,
			legalHoldReason: 'Payment transaction ledger records are retained for statutory accounting and chargeback obligations.',
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('payment_webhook_events' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-payments', $categoryKey, 0, 0, $dryRun);
		}

		$table = $this->tableNames->resolve('ecommerce_payment_webhook_events');
		$where = 'received_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-payments', $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);

		return new RetentionPruneResult(self::KEY, 'iikiti-ecommerce-payments', $categoryKey, $deleted, 0, false);
	}
}
