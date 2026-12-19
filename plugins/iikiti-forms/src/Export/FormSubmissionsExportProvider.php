<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Export;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportDatasetProviderInterface;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportFieldType;
use iikiti\CMS\Export\Contract\ExportPreviewResult;
use iikiti\CMS\Export\Contract\ExportRequest;
use iikiti\CMS\Export\Contract\ExportResult;
use iikiti\CMS\Export\Provider\ExportProviderSupport;
use iikiti\Extension\Forms\Entity\FormSubmission;

/**
 * Exports form submissions for a site. Strictly excludes ip_hash and content_hash.
 */
final readonly class FormSubmissionsExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'form_submissions';

	public function __construct(
		private Connection $connection,
		private ExportProviderSupport $support,
	) {
	}

	public function getDatasets(int $siteId): array
	{
		return [$this->definition()];
	}

	public function supports(string $datasetKey, int $siteId): bool
	{
		return self::DATASET_KEY === $datasetKey;
	}

	public function preview(ExportRequest $request, int $sampleLimit = 5): ExportPreviewResult
	{
		$def = $this->definition();
		$data = $this->fetchRows($def, $request, isPreview: true, sampleLimit: $sampleLimit);

		return $this->support->finalizePreviewResult($def, $request, $data['rows'], $sampleLimit, $data['sqlTotal'], $data['truncated']);
	}

	public function export(ExportRequest $request): ExportResult
	{
		return $this->support->measure('iikiti.export.form_submissions', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Form Submissions',
			group: 'Forms',
			description: 'Export form submissions (excluding ip_hash and content_hash).',
			pluginSlug: 'iikiti-forms',
			requiredPermission: 'ROLE_SITE_MANAGER',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 's.id'),
				new ExportFieldDefinition('form_id', 'Form ID', ExportFieldType::Int, sqlExpression: 's.form_id'),
				new ExportFieldDefinition('form_slug', 'Form Slug', ExportFieldType::String, sqlExpression: 's.form_slug'),
				new ExportFieldDefinition('status', 'Status', ExportFieldType::Enum, enumValues: [
					FormSubmission::STATUS_NEW,
					FormSubmission::STATUS_READ,
					FormSubmission::STATUS_SPAM,
					FormSubmission::STATUS_ARCHIVED,
				], sqlExpression: 's.status'),
				new ExportFieldDefinition('submitter_user_id', 'Submitter User ID', ExportFieldType::Int, sqlExpression: 's.submitter_user_id'),
				new ExportFieldDefinition('payload', 'Payload (JSON)', ExportFieldType::String, filterable: false),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 's.created_at'),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$table = $this->support->resolveTable('form_submissions');
		$where = ['s.site_id = :siteId'];
		$params = ['siteId' => $request->siteId];
		$types = [];

		if (ExportRequest::MODE_SELECTED === $request->mode && [] !== $request->selectedIds) {
			$where[] = 's.id IN (:selectedIds)';
			$params['selectedIds'] = $request->selectedIds;
			$types['selectedIds'] = ArrayParameterType::INTEGER;
		}

		$canPushDown = $this->support->canPushDownSql($request->conditions, $def);
		if ($canPushDown && null !== $request->conditions && !$request->conditions->isEmpty()) {
			$compiled = $this->support->compileSqlConditions($request->conditions, $def);
			if ('' !== $compiled['sql']) {
				$where[] = '('.$compiled['sql'].')';
				$params = array_merge($params, $compiled['params']);
				$types = array_merge($types, $compiled['types']);
			}
		}

		$whereSql = implode(' AND ', $where);
		$sqlTotal = null;
		if ($canPushDown) {
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s s WHERE %s', $table, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT s.id, s.form_id, s.form_slug, s.status, s.submitter_user_id, s.payload, s.created_at
				 FROM %s s WHERE %s ORDER BY s.created_at DESC, s.id DESC LIMIT %d',
				$table,
				$whereSql,
				$limit + ($canPushDown ? 0 : 1),
			),
			$params,
			$types,
		);

		$scanTruncated = !$canPushDown && count($rawRows) > $limit;
		if ($scanTruncated) {
			$rawRows = array_slice($rawRows, 0, $limit);
		}

		$rows = [];
		foreach ($rawRows as $r) {
			$payload = $r['payload'];
			if (is_array($payload)) {
				$payload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			}
			$rows[] = [
				'id' => (int) $r['id'],
				'form_id' => (int) $r['form_id'],
				'form_slug' => (string) $r['form_slug'],
				'status' => (string) $r['status'],
				'submitter_user_id' => null !== $r['submitter_user_id'] ? (int) $r['submitter_user_id'] : null,
				'payload' => is_string($payload) ? $payload : '{}',
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_at'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}
}
