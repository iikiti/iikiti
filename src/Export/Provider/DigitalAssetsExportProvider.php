<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportDatasetProviderInterface;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportFieldType;
use iikiti\CMS\Export\Contract\ExportPreviewResult;
use iikiti\CMS\Export\Contract\ExportRequest;
use iikiti\CMS\Export\Contract\ExportResult;

final readonly class DigitalAssetsExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'digital_assets';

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
		return $this->support->measure('iikiti.export.digital_assets', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Digital Assets',
			group: 'Media',
			description: 'Export uploaded and external digital asset metadata (excluding private access tokens).',
			pluginSlug: null,
			requiredPermission: 'ROLE_EDITOR',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('title', 'Title', ExportFieldType::String, sqlExpression: 'o.asset_title'),
				new ExportFieldDefinition('original_name', 'Filename', ExportFieldType::String, sqlExpression: 'o.asset_original_name'),
				new ExportFieldDefinition('mime_type', 'MIME Type', ExportFieldType::String, sqlExpression: 'o.asset_mime_type'),
				new ExportFieldDefinition('size_bytes', 'Size (Bytes)', ExportFieldType::Int, sqlExpression: 'o.asset_size'),
				new ExportFieldDefinition('visibility', 'Visibility', ExportFieldType::Enum, enumValues: ['public', 'private'], sqlExpression: 'o.asset_visibility'),
				new ExportFieldDefinition('processing_status', 'Processing Status', ExportFieldType::String, sqlExpression: 'o.asset_processing_status'),
				new ExportFieldDefinition('width', 'Width (px)', ExportFieldType::Int, sqlExpression: 'o.asset_width', defaultSelected: false),
				new ExportFieldDefinition('height', 'Height (px)', ExportFieldType::Int, sqlExpression: 'o.asset_height', defaultSelected: false),
				new ExportFieldDefinition('site_id', 'Site ID', ExportFieldType::Int, sqlExpression: 'o.site_id'),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.created_date'),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$table = $this->support->resolveObjectsTable();
		$grantsTable = $this->support->resolveTable('digital_asset_site_grants');
		// AbstractDigitalAsset uses SITE_SPECIFIC = false (site_id = 0 for all tenants);
		// enforce per-site isolation exclusively via digital_asset_site_grants.
		$where = [
			sprintf('EXISTS (SELECT 1 FROM %s g WHERE g.asset_id = o.id AND g.site_id = :siteId)', $grantsTable),
			"o.type IN ('uploadeddigitalasset', 'externaldigitalasset')",
		];
		$params = ['siteId' => $request->siteId];
		$types = [];

		if (ExportRequest::MODE_SELECTED === $request->mode && [] !== $request->selectedIds) {
			$where[] = 'o.id IN (:selectedIds)';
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
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s o WHERE %s', $table, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT o.id, o.asset_title, o.asset_original_name, o.asset_mime_type, o.asset_size, o.asset_visibility, o.asset_processing_status, o.asset_width, o.asset_height, o.site_id, o.created_date
				 FROM %s o WHERE %s ORDER BY o.id ASC LIMIT %d',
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
			$rows[] = [
				'id' => (int) $r['id'],
				'title' => $r['asset_title'],
				'original_name' => $r['asset_original_name'],
				'mime_type' => $r['asset_mime_type'],
				'size_bytes' => null !== $r['asset_size'] ? (int) $r['asset_size'] : null,
				'visibility' => $r['asset_visibility'],
				'processing_status' => $r['asset_processing_status'],
				'width' => null !== $r['asset_width'] ? (int) $r['asset_width'] : null,
				'height' => null !== $r['asset_height'] ? (int) $r['asset_height'] : null,
				'site_id' => (int) $r['site_id'],
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_date'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}
}
