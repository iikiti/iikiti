<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsPartial\Privacy;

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

final readonly class FormsPartialDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-forms-partial.partials';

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
		return 'iikiti-forms-partial';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Partial Form Captures';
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
				categoryKey: 'partial_submissions',
				label: 'Abandoned Partial Form Submissions',
				description: 'In-progress form field values captured prior to final submission.',
				defaultRetentionDays: 3,
				minRetentionDays: 1,
				maxRetentionDays: 90,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'legitimate_interest',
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
		if (!$subject->hasEmail()) {
			return DataSubjectExportResult::empty(self::KEY, 'iikiti-forms-partial');
		}

		$table = $this->tableNames->resolve('form_partial_submissions');
		$where = 'LOWER(payload::text) LIKE :emailLike';
		$params = ['emailLike' => '%'.$subject->email.'%'];
		if ($context->siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, form_id, partial_uuid, payload, page_url, locale, created_at FROM %s WHERE %s ORDER BY id DESC LIMIT 500', $table, $where),
			$params,
		);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'iikiti-forms-partial',
			records: [] === $rows ? [] : ['form_partial_submissions' => $rows],
			recordCount: \count($rows),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasEmail()) {
			return DataSubjectErasureResult::noData(self::KEY, 'iikiti-forms-partial');
		}

		$table = $this->tableNames->resolve('form_partial_submissions');
		$where = 'LOWER(payload::text) LIKE :emailLike';
		$params = ['emailLike' => '%'.$subject->email.'%'];
		if ($context->siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $context->siteId;
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);

		return 0 === $deleted ?
			DataSubjectErasureResult::noData(self::KEY, 'iikiti-forms-partial') :
			new DataSubjectErasureResult(self::KEY, 'iikiti-forms-partial', DataSubjectErasureOutcome::ERASED, $deleted);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if ('partial_submissions' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, 'iikiti-forms-partial', $categoryKey, 0, 0, $dryRun);
		}

		$table = $this->tableNames->resolve('form_partial_submissions');
		$where = 'created_at < :cutoff';
		$params = ['cutoff' => $cutoff->format('Y-m-d H:i:sP')];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);

			return new RetentionPruneResult(self::KEY, 'iikiti-forms-partial', $categoryKey, $count, 0, true);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);

		return new RetentionPruneResult(self::KEY, 'iikiti-forms-partial', $categoryKey, $deleted, 0, false);
	}
}
