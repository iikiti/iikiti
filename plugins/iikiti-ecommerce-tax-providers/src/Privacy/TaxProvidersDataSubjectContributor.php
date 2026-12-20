<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Privacy;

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
use iikiti\Extension\EcommerceTaxProviders\EcommerceTaxProvidersBundle;

final readonly class TaxProvidersDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-tax-providers.transactions';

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
		return EcommerceTaxProvidersBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'E-Commerce Live Tax Transactions & VAT IDs';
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
				categoryKey: 'tax_transactions',
				label: 'Live Tax Transactions & VAT IDs',
				description: 'Order-linked tax transaction metadata and customer VAT IDs.',
				defaultRetentionDays: 2555,
				minRetentionDays: 365,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'legal_obligation',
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
		if (!$subject->hasUserId()) {
			return DataSubjectExportResult::empty(self::KEY, EcommerceTaxProvidersBundle::PLUGIN_SLUG);
		}

		$txTable = $this->tableNames->resolve('ecommerce_tax_transactions');
		$orderTable = $this->tableNames->resolve('ecommerce_orders');
		$where = 'o.user_id = :uid';
		$params = ['uid' => $subject->userId];
		if ($context->siteId > 0) {
			$where .= ' AND t.site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT t.order_number, t.provider_code, t.state, t.total_tax_minor, t.currency_code, t.vat_reverse_charge, t.customer_vat_id, t.created_at FROM %s t INNER JOIN %s o ON o.id = t.order_id WHERE %s ORDER BY t.id DESC',
				$txTable,
				$orderTable,
				$where,
			),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceTaxProvidersBundle::PLUGIN_SLUG,
			records: [] === $rows ? [] : ['tax_transactions' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId()) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceTaxProvidersBundle::PLUGIN_SLUG);
		}

		$txTable = $this->tableNames->resolve('ecommerce_tax_transactions');
		$orderTable = $this->tableNames->resolve('ecommerce_orders');
		$where = 'o.user_id = :uid AND t.customer_vat_id IS NOT NULL';
		$params = ['uid' => $subject->userId];
		if ($context->siteId > 0) {
			$where .= ' AND t.site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$updated = (int) $this->connection->executeStatement(
			sprintf('UPDATE %s t SET customer_vat_id = NULL FROM %s o WHERE o.id = t.order_id AND %s', $txTable, $orderTable, $where),
			$params,
		);

		return 0 === $updated ?
			DataSubjectErasureResult::noData(self::KEY, EcommerceTaxProvidersBundle::PLUGIN_SLUG) :
			new DataSubjectErasureResult(self::KEY, EcommerceTaxProvidersBundle::PLUGIN_SLUG, DataSubjectErasureOutcome::ANONYMIZED, $updated);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		$vatTable = $this->tableNames->resolve('ecommerce_vat_validations');
		$where = 'expires_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:s')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}
		$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $vatTable, $where), $params);
		if ($dryRun || 0 === $count) {
			return new RetentionPruneResult(self::KEY, EcommerceTaxProvidersBundle::PLUGIN_SLUG, $categoryKey, $count, 0, $dryRun);
		}
		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $vatTable, $where), $params);

		return new RetentionPruneResult(self::KEY, EcommerceTaxProvidersBundle::PLUGIN_SLUG, $categoryKey, $count, $deleted, false);
	}
}
