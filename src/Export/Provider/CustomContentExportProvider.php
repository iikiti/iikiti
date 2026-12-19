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

/**
 * Dynamically exposes every visible ContentTypeDefinition (`site_id IN (0, :siteId)`)
 * as a `custom_content:<slug>` dataset, exporting strictly site-scoped entries.
 */
final readonly class CustomContentExportProvider implements ExportDatasetProviderInterface
{
	public const string KEY_PREFIX = 'custom_content:';

	public function __construct(
		private Connection $connection,
		private ExportProviderSupport $support,
	) {
	}

	public function getDatasets(int $siteId): array
	{
		$table = $this->support->resolveObjectsTable();
		$defs = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT id, ct_slug, ct_label, ct_plural_label
				 FROM %s
				 WHERE type = 'contenttypedefinition' AND site_id IN (0, :siteId) AND ct_slug IS NOT NULL AND ct_slug <> ''
				 ORDER BY ct_label ASC, ct_slug ASC",
				$table,
			),
			['siteId' => $siteId],
		);

		if ([] === $defs) {
			return [];
		}

		$defIds = array_map(static fn (array $r): int => (int) $r['id'], $defs);
		$props = $this->support->batchLoadProperties($defIds, ['field_schema']);

		$datasets = [];
		$seenSlugs = [];
		foreach ($defs as $defRow) {
			$slug = strtolower(trim((string) $defRow['ct_slug']));
			if ('' === $slug || isset($seenSlugs[$slug])) {
				continue;
			}
			$seenSlugs[$slug] = true;

			$id = (int) $defRow['id'];
			$label = trim((string) ($defRow['ct_plural_label'] ?? $defRow['ct_label'] ?? $slug));
			if ('' === $label) {
				$label = $slug;
			}
			$schema = is_array($props[$id]['field_schema'] ?? null) ? $props[$id]['field_schema'] : [];

			$datasets[] = $this->buildDefinition($slug, $label, $schema);
		}

		return $datasets;
	}

	public function supports(string $datasetKey, int $siteId): bool
	{
		if (!str_starts_with($datasetKey, self::KEY_PREFIX)) {
			return false;
		}
		$slug = substr($datasetKey, strlen(self::KEY_PREFIX));
		if ('' === $slug) {
			return false;
		}

		$table = $this->support->resolveObjectsTable();
		$exists = $this->connection->fetchOne(
			sprintf("SELECT 1 FROM %s WHERE type = 'contenttypedefinition' AND site_id IN (0, :siteId) AND ct_slug = :slug LIMIT 1", $table),
			['siteId' => $siteId, 'slug' => $slug],
		);

		return false !== $exists;
	}

	public function preview(ExportRequest $request, int $sampleLimit = 5): ExportPreviewResult
	{
		$meta = $this->findDefinitionMeta($request->datasetKey, $request->siteId);
		$data = $this->fetchRows($meta['definition'], $meta['slug'], $meta['customKeys'], $request, isPreview: true, sampleLimit: $sampleLimit);

		return $this->support->finalizePreviewResult($meta['definition'], $request, $data['rows'], $sampleLimit, $data['sqlTotal'], $data['truncated']);
	}

	public function export(ExportRequest $request): ExportResult
	{
		return $this->support->measure('iikiti.export.custom_content', function () use ($request): ExportResult {
			$meta = $this->findDefinitionMeta($request->datasetKey, $request->siteId);
			$data = $this->fetchRows($meta['definition'], $meta['slug'], $meta['customKeys'], $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($meta['definition'], $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	/**
	 * @return array{definition: ExportDatasetDefinition, slug: string, customKeys: list<string>}
	 */
	private function findDefinitionMeta(string $datasetKey, int $siteId): array
	{
		$slug = substr($datasetKey, strlen(self::KEY_PREFIX));
		$table = $this->support->resolveObjectsTable();
		$defRow = $this->connection->fetchAssociative(
			sprintf(
				"SELECT id, ct_slug, ct_label, ct_plural_label
				 FROM %s
				 WHERE type = 'contenttypedefinition' AND site_id IN (0, :siteId) AND ct_slug = :slug
				 ORDER BY site_id DESC
				 LIMIT 1",
				$table,
			),
			['siteId' => $siteId, 'slug' => $slug],
		);
		if (false === $defRow) {
			throw new \InvalidArgumentException(sprintf('Content type "%s" not found.', $slug));
		}

		$id = (int) $defRow['id'];
		$label = trim((string) ($defRow['ct_plural_label'] ?? $defRow['ct_label'] ?? $slug));
		$props = $this->support->batchLoadProperties([$id], ['field_schema']);
		$schema = is_array($props[$id]['field_schema'] ?? null) ? $props[$id]['field_schema'] : [];

		$definition = $this->buildDefinition($slug, '' !== $label ? $label : $slug, $schema);
		$baseKeys = ['id', 'title', 'slug', 'path', 'publish_state', 'is_published', 'created_at', 'publish_at'];
		$customKeys = [];
		foreach ($definition->fields as $field) {
			if (!in_array($field->key, $baseKeys, true)) {
				$customKeys[] = $field->key;
			}
		}

		return ['definition' => $definition, 'slug' => $slug, 'customKeys' => $customKeys];
	}

	/**
	 * @param array<int|string, mixed> $schema
	 */
	private function buildDefinition(string $slug, string $pluralLabel, array $schema): ExportDatasetDefinition
	{
		$fields = [
			new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
			new ExportFieldDefinition('title', 'Title', ExportFieldType::String),
			new ExportFieldDefinition('slug', 'Slug', ExportFieldType::String, sqlExpression: 'o.cce_slug'),
			new ExportFieldDefinition('path', 'Path', ExportFieldType::String, sqlExpression: 'o.cce_path'),
			new ExportFieldDefinition('publish_state', 'Publish State', ExportFieldType::Enum, enumValues: ['draft', 'published', 'unpublished', 'archived'], sqlExpression: 'o.publish_state'),
			new ExportFieldDefinition('is_published', 'Published', ExportFieldType::Bool, sqlExpression: 'o.is_published'),
			new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.created_date'),
			new ExportFieldDefinition('publish_at', 'Publish At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.publish_at', defaultSelected: false),
		];

		$seen = ['id' => true, 'title' => true, 'slug' => true, 'path' => true, 'publish_state' => true, 'is_published' => true, 'created_at' => true, 'publish_at' => true];

		foreach ($schema as $rawField) {
			if (!is_array($rawField)) {
				continue;
			}
			$name = is_string($rawField['name'] ?? null) ? trim($rawField['name']) : '';
			if ('' === $name || isset($seen[$name])) {
				continue;
			}

			// Exclude explicitly sensitive or secret fields.
			$rawType = strtolower(trim((string) ($rawField['type'] ?? 'string')));
			if (true === ($rawField['sensitive'] ?? false) || true === ($rawField['secret'] ?? false) || in_array($rawType, ['password', 'secret'], true)) {
				continue;
			}

			$seen[$name] = true;
			$fieldLabel = is_string($rawField['label'] ?? null) && '' !== trim($rawField['label']) ? trim($rawField['label']) : $name;
			$exportType = match ($rawType) {
				'integer', 'int' => ExportFieldType::Int,
				'number', 'float', 'decimal' => ExportFieldType::Float,
				'boolean', 'bool' => ExportFieldType::Bool,
				'date', 'datetime', 'timestamp' => ExportFieldType::Datetime,
				'select', 'enum' => ExportFieldType::Enum,
				default => ExportFieldType::String,
			};

			$enumValues = [];
			if (ExportFieldType::Enum === $exportType && is_array($rawField['options'] ?? null)) {
				foreach ($rawField['options'] as $opt) {
					if (is_string($opt) && '' !== trim($opt)) {
						$enumValues[] = trim($opt);
					} elseif (is_array($opt) && is_string($opt['value'] ?? null)) {
						$enumValues[] = $opt['value'];
					}
				}
			}

			$fields[] = new ExportFieldDefinition($name, $fieldLabel, $exportType, filterable: true, defaultSelected: true, enumValues: $enumValues);
		}

		return new ExportDatasetDefinition(
			key: self::KEY_PREFIX.$slug,
			label: $pluralLabel,
			group: 'Custom Content',
			description: sprintf('Export "%s" custom content entries and their non-sensitive schema fields.', $pluralLabel),
			pluginSlug: null,
			requiredPermission: 'CustomContentEntry:read',
			siteScoped: true,
			fields: $fields,
		);
	}

	/**
	 * @param list<string> $customKeys
	 *
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(
		ExportDatasetDefinition $def,
		string $slug,
		array $customKeys,
		ExportRequest $request,
		bool $isPreview,
		int $sampleLimit,
	): array {
		$table = $this->support->resolveObjectsTable();
		$where = ['o.site_id = :siteId', "o.type = 'customcontententry'", 'o.cce_content_type_slug = :typeSlug'];
		$params = ['siteId' => $request->siteId, 'typeSlug' => $slug];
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
				'SELECT o.id, o.cce_slug, o.cce_path, o.publish_state, o.is_published, o.created_date, o.publish_at
				 FROM %s o
				 WHERE %s
				 ORDER BY o.id ASC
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
		$propNames = array_values(array_unique(array_merge(['title'], $customKeys)));
		$props = $this->support->batchLoadProperties($ids, $propNames);

		$rows = [];
		foreach ($rawRows as $r) {
			$id = (int) $r['id'];
			$p = $props[$id] ?? [];
			$row = [
				'id' => $id,
				'title' => is_string($p['title'] ?? null) ? $p['title'] : (string) ($r['cce_slug'] ?? ''),
				'slug' => $r['cce_slug'],
				'path' => $r['cce_path'],
				'publish_state' => $r['publish_state'] ?? 'draft',
				'is_published' => (bool) ($r['is_published'] ?? false),
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_date'] ?? null),
				'publish_at' => ExportProviderSupport::formatUtcTimestamp($r['publish_at'] ?? null),
			];
			foreach ($customKeys as $key) {
				$row[$key] = $p[$key] ?? null;
			}
			$rows[] = $row;
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}
}
