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

final readonly class PagesExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'pages';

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
		return $this->support->measure('iikiti.export.pages', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Pages',
			group: 'Content',
			description: 'Export CMS pages including hierarchy, slugs, paths, and publication status.',
			pluginSlug: null,
			requiredPermission: 'Page:read',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('title', 'Title', ExportFieldType::String),
				new ExportFieldDefinition('slug', 'Slug', ExportFieldType::String),
				new ExportFieldDefinition('path', 'Path', ExportFieldType::String, sqlExpression: 'o.page_path'),
				new ExportFieldDefinition('publish_state', 'Publish State', ExportFieldType::Enum, enumValues: ['draft', 'published', 'unpublished', 'archived'], sqlExpression: 'o.publish_state'),
				new ExportFieldDefinition('is_published', 'Published', ExportFieldType::Bool, sqlExpression: 'o.is_published'),
				new ExportFieldDefinition('parent_id', 'Parent ID', ExportFieldType::Int, sqlExpression: 'o.page_parent_id'),
				new ExportFieldDefinition('position', 'Position', ExportFieldType::Int, sqlExpression: 'o.page_position'),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.created_date'),
				new ExportFieldDefinition('publish_at', 'Publish At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.publish_at', defaultSelected: false),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$table = $this->support->resolveObjectsTable();
		$where = ['o.site_id = :siteId', "o.type = 'page'"];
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
		$limit = $def->maxRows;
		if ($canPushDown) {
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s o WHERE %s', $table, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT o.id, o.page_path, o.publish_state, o.is_published, o.page_parent_id, o.page_position, o.created_date, o.publish_at
				 FROM %s o
				 WHERE %s
				 ORDER BY o.page_position ASC, o.id ASC
				 LIMIT %d',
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

		$ids = array_map(static fn (array $r): int => (int) $r['id'], $rawRows);
		$props = $this->support->batchLoadProperties($ids, ['title', 'slug']);

		$rows = [];
		foreach ($rawRows as $r) {
			$id = (int) $r['id'];
			$p = $props[$id] ?? [];
			$rows[] = [
				'id' => $id,
				'title' => is_string($p['title'] ?? null) ? $p['title'] : '',
				'slug' => is_string($p['slug'] ?? null) ? $p['slug'] : '',
				'path' => $r['page_path'],
				'publish_state' => $r['publish_state'] ?? 'draft',
				'is_published' => (bool) ($r['is_published'] ?? false),
				'parent_id' => null !== $r['page_parent_id'] ? (int) $r['page_parent_id'] : null,
				'position' => null !== $r['page_position'] ? (int) $r['page_position'] : 0,
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_date'] ?? null),
				'publish_at' => ExportProviderSupport::formatUtcTimestamp($r['publish_at'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}
}
