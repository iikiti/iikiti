<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Export;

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
use iikiti\Extension\EcommerceCatalog\EcommerceCatalogBundle;
use iikiti\Extension\EcommerceCatalog\Entity\Product;

final readonly class ProductsExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'products';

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
		return $this->support->measure('iikiti.export.products', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Products',
			group: 'E-Commerce',
			description: 'Export catalog products with pricing ranges, currency, variant counts, and SKUs.',
			pluginSlug: EcommerceCatalogBundle::PLUGIN_SLUG,
			requiredPermission: 'ROLE_SITE_MANAGER',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('slug', 'Slug', ExportFieldType::String, sqlExpression: 'o.ecom_slug'),
				new ExportFieldDefinition('title', 'Title', ExportFieldType::String),
				new ExportFieldDefinition('product_kind', 'Product Kind', ExportFieldType::Enum, enumValues: [
					Product::KIND_SIMPLE,
					Product::KIND_CONFIGURABLE,
					Product::KIND_VIRTUAL_DOWNLOADABLE,
					Product::KIND_BUNDLE,
				], sqlExpression: 'o.ecom_product_kind'),
				new ExportFieldDefinition('tax_category_code', 'Tax Category', ExportFieldType::String, sqlExpression: 'o.ecom_tax_category_code'),
				new ExportFieldDefinition('min_price_minor', 'Min Price Minor', ExportFieldType::Int, sqlExpression: 'o.ecom_min_price_minor'),
				new ExportFieldDefinition('max_price_minor', 'Max Price Minor', ExportFieldType::Int, sqlExpression: 'o.ecom_max_price_minor'),
				new ExportFieldDefinition('base_currency', 'Currency', ExportFieldType::String, sqlExpression: 'o.ecom_base_currency'),
				new ExportFieldDefinition('variant_count', 'Variant Count', ExportFieldType::Int, filterable: false),
				new ExportFieldDefinition('skus', 'SKUs', ExportFieldType::String, filterable: false),
				new ExportFieldDefinition('is_published', 'Published', ExportFieldType::Bool, sqlExpression: 'o.is_published'),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.created_date'),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$objectsTable = $this->support->resolveObjectsTable();
		$where = ['o.site_id = :siteId', "o.type = 'product'"];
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
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s o WHERE %s', $objectsTable, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT o.id, o.ecom_slug, o.ecom_product_kind, o.ecom_tax_category_code, o.ecom_min_price_minor,
				        o.ecom_max_price_minor, o.ecom_base_currency, o.is_published, o.created_date
				 FROM %s o WHERE %s ORDER BY o.id ASC LIMIT %d',
				$objectsTable,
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

		$productIds = array_map(static fn (array $r): int => (int) $r['id'], $rawRows);
		$props = $this->support->batchLoadProperties($productIds, ['title']);
		$variantMeta = $this->batchLoadVariants($request->siteId, $productIds);

		$rows = [];
		foreach ($rawRows as $r) {
			$id = (int) $r['id'];
			$p = $props[$id] ?? [];
			$vm = $variantMeta[$id] ?? ['count' => 0, 'skus' => ''];

			$rows[] = [
				'id' => $id,
				'slug' => (string) ($r['ecom_slug'] ?? ''),
				'title' => is_string($p['title'] ?? null) ? $p['title'] : (string) ($r['ecom_slug'] ?? ''),
				'product_kind' => (string) ($r['ecom_product_kind'] ?? Product::KIND_SIMPLE),
				'tax_category_code' => (string) ($r['ecom_tax_category_code'] ?? 'standard'),
				'min_price_minor' => null !== $r['ecom_min_price_minor'] ? (int) $r['ecom_min_price_minor'] : null,
				'max_price_minor' => null !== $r['ecom_max_price_minor'] ? (int) $r['ecom_max_price_minor'] : null,
				'base_currency' => (string) ($r['ecom_base_currency'] ?? 'USD'),
				'variant_count' => $vm['count'],
				'skus' => $vm['skus'],
				'is_published' => (bool) ($r['is_published'] ?? false),
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_date'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}

	/**
	 * @param list<int> $productIds
	 *
	 * @return array<int, array{count: int, skus: string}>
	 */
	private function batchLoadVariants(int $siteId, array $productIds): array
	{
		if ([] === $productIds) {
			return [];
		}

		$table = $this->support->resolveTable('ecommerce_product_variants');
		$out = [];
		foreach (array_chunk($productIds, 2000) as $chunk) {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					"SELECT product_id, COUNT(*) AS cnt, STRING_AGG(sku, ', ' ORDER BY sku ASC) AS skus
					 FROM %s WHERE site_id = :siteId AND product_id IN (:productIds) GROUP BY product_id",
					$table,
				),
				['siteId' => $siteId, 'productIds' => $chunk],
				['productIds' => ArrayParameterType::INTEGER],
			);
			foreach ($rows as $row) {
				$out[(int) $row['product_id']] = [
					'count' => (int) $row['cnt'],
					'skus' => (string) ($row['skus'] ?? ''),
				];
			}
		}

		return $out;
	}
}
