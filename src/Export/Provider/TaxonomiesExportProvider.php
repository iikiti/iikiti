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

final readonly class TaxonomiesExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_TAXONOMIES = 'taxonomies';
	public const string DATASET_TERMS = 'taxonomy_terms';

	public function __construct(
		private Connection $connection,
		private ExportProviderSupport $support,
	) {
	}

	public function getDatasets(int $siteId): array
	{
		return [$this->taxonomiesDefinition(), $this->termsDefinition()];
	}

	public function supports(string $datasetKey, int $siteId): bool
	{
		return self::DATASET_TAXONOMIES === $datasetKey || self::DATASET_TERMS === $datasetKey;
	}

	public function preview(ExportRequest $request, int $sampleLimit = 5): ExportPreviewResult
	{
		if (self::DATASET_TERMS === $request->datasetKey) {
			$def = $this->termsDefinition();
			$data = $this->fetchTerms($def, $request, true, $sampleLimit);
		} else {
			$def = $this->taxonomiesDefinition();
			$data = $this->fetchTaxonomies($def, $request, true, $sampleLimit);
		}

		return $this->support->finalizePreviewResult($def, $request, $data['rows'], $sampleLimit, $data['sqlTotal'], $data['truncated']);
	}

	public function export(ExportRequest $request): ExportResult
	{
		return $this->support->measure('iikiti.export.'.$request->datasetKey, function () use ($request): ExportResult {
			if (self::DATASET_TERMS === $request->datasetKey) {
				$def = $this->termsDefinition();
				$data = $this->fetchTerms($def, $request, false, 0);
			} else {
				$def = $this->taxonomiesDefinition();
				$data = $this->fetchTaxonomies($def, $request, false, 0);
			}

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function taxonomiesDefinition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_TAXONOMIES,
			label: 'Taxonomies',
			group: 'Content',
			description: 'Export taxonomy definitions visible to the current site (including global taxonomies).',
			pluginSlug: null,
			requiredPermission: 'Taxonomy:read',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('slug', 'Slug', ExportFieldType::String, sqlExpression: 'o.taxonomy_slug'),
				new ExportFieldDefinition('label', 'Label', ExportFieldType::String),
				new ExportFieldDefinition('hierarchical', 'Hierarchical', ExportFieldType::Bool, sqlExpression: 'o.taxonomy_hierarchical'),
				new ExportFieldDefinition('object_types', 'Object Types', ExportFieldType::String),
				new ExportFieldDefinition('site_id', 'Site ID', ExportFieldType::Int, sqlExpression: 'o.site_id'),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.created_date'),
			],
		);
	}

	private function termsDefinition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_TERMS,
			label: 'Taxonomy Terms',
			group: 'Content',
			description: 'Export taxonomy terms visible to the current site (including global terms).',
			pluginSlug: null,
			requiredPermission: 'Taxonomy:read',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('taxonomy_id', 'Taxonomy ID', ExportFieldType::Int, sqlExpression: 'o.term_taxonomy_id'),
				new ExportFieldDefinition('taxonomy_slug', 'Taxonomy Slug', ExportFieldType::String),
				new ExportFieldDefinition('name', 'Name', ExportFieldType::String),
				new ExportFieldDefinition('slug', 'Slug', ExportFieldType::String, sqlExpression: 'o.term_slug'),
				new ExportFieldDefinition('path', 'Path', ExportFieldType::String, sqlExpression: 'o.term_path'),
				new ExportFieldDefinition('parent_id', 'Parent ID', ExportFieldType::Int, sqlExpression: 'o.term_parent_id'),
				new ExportFieldDefinition('position', 'Position', ExportFieldType::Int, sqlExpression: 'o.term_position'),
				new ExportFieldDefinition('site_id', 'Site ID', ExportFieldType::Int, sqlExpression: 'o.site_id'),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.created_date'),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchTaxonomies(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$table = $this->support->resolveObjectsTable();
		$where = ['o.site_id IN (0, :siteId)', "o.type = 'taxonomy'"];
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
				'SELECT o.id, o.taxonomy_slug, o.taxonomy_hierarchical, o.taxonomy_object_types, o.site_id, o.created_date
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

		$ids = array_map(static fn (array $r): int => (int) $r['id'], $rawRows);
		$props = $this->support->batchLoadProperties($ids, ['label']);

		$rows = [];
		foreach ($rawRows as $r) {
			$id = (int) $r['id'];
			$objTypes = is_string($r['taxonomy_object_types'] ?? null) ?
				json_decode($r['taxonomy_object_types'], true) :
				($r['taxonomy_object_types'] ?? []);
			$rows[] = [
				'id' => $id,
				'slug' => $r['taxonomy_slug'],
				'label' => is_string($props[$id]['label'] ?? null) ? $props[$id]['label'] : (string) ($r['taxonomy_slug'] ?? ''),
				'hierarchical' => (bool) ($r['taxonomy_hierarchical'] ?? false),
				'object_types' => is_array($objTypes) ? implode(', ', array_map('strval', $objTypes)) : '',
				'site_id' => (int) $r['site_id'],
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_date'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchTerms(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$table = $this->support->resolveObjectsTable();
		$where = ['o.site_id IN (0, :siteId)', "o.type = 'taxonomyterm'"];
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
				'SELECT o.id, o.term_taxonomy_id, o.term_slug, o.term_path, o.term_parent_id, o.term_position, o.site_id, o.created_date
				 FROM %s o WHERE %s ORDER BY o.term_taxonomy_id ASC, o.term_position ASC, o.id ASC LIMIT %d',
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
		$props = $this->support->batchLoadProperties($ids, ['name', 'label']);

		$taxIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['term_taxonomy_id'] ?? 0), $rawRows), static fn (int $i): bool => $i > 0)));
		$taxSlugs = [];
		if ([] !== $taxIds) {
			$taxRows = $this->connection->fetchAllAssociative(
				sprintf("SELECT id, taxonomy_slug FROM %s WHERE type = 'taxonomy' AND site_id IN (0, :siteId) AND id IN (:taxIds)", $table),
				['siteId' => $request->siteId, 'taxIds' => $taxIds],
				['taxIds' => ArrayParameterType::INTEGER],
			);
			foreach ($taxRows as $tr) {
				$taxSlugs[(int) $tr['id']] = (string) ($tr['taxonomy_slug'] ?? '');
			}
		}

		$rows = [];
		foreach ($rawRows as $r) {
			$id = (int) $r['id'];
			$taxId = (int) ($r['term_taxonomy_id'] ?? 0);
			$p = $props[$id] ?? [];
			$name = is_string($p['name'] ?? null) ? $p['name'] : (is_string($p['label'] ?? null) ? $p['label'] : (string) ($r['term_slug'] ?? ''));

			$rows[] = [
				'id' => $id,
				'taxonomy_id' => $taxId,
				'taxonomy_slug' => $taxSlugs[$taxId] ?? '',
				'name' => $name,
				'slug' => $r['term_slug'],
				'path' => $r['term_path'],
				'parent_id' => null !== $r['term_parent_id'] ? (int) $r['term_parent_id'] : null,
				'position' => null !== $r['term_position'] ? (int) $r['term_position'] : 0,
				'site_id' => (int) $r['site_id'],
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_date'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}
}
