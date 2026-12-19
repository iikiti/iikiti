<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Export;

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
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Order;

/**
 * Exports e-commerce orders for a site. Strictly excludes guest_access_token_hash.
 */
final readonly class OrdersExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'orders';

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
		return $this->support->measure('iikiti.export.orders', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Orders',
			group: 'E-Commerce',
			description: 'Export customer orders with status, totals, currency, and line-item counts (excluding guest access token hashes).',
			pluginSlug: EcommerceCheckoutBundle::PLUGIN_SLUG,
			requiredPermission: 'ROLE_SITE_MANAGER',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'Order ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('order_number', 'Order Number', ExportFieldType::String, sqlExpression: 'o.order_number'),
				new ExportFieldDefinition('state', 'State', ExportFieldType::Enum, enumValues: [
					Order::STATE_DRAFT,
					Order::STATE_AWAITING_PAYMENT,
					Order::STATE_PAYMENT_FAILED,
					Order::STATE_PAID,
					Order::STATE_PROCESSING,
					Order::STATE_PARTIALLY_SHIPPED,
					Order::STATE_SHIPPED,
					Order::STATE_COMPLETED,
					Order::STATE_CANCELLED,
					Order::STATE_REFUNDED,
				], sqlExpression: 'o.state'),
				new ExportFieldDefinition('customer_email', 'Customer Email', ExportFieldType::String, sqlExpression: 'o.customer_email'),
				new ExportFieldDefinition('user_id', 'User ID', ExportFieldType::Int, sqlExpression: 'o.user_id'),
				new ExportFieldDefinition('total_minor', 'Total Minor', ExportFieldType::Int, sqlExpression: 'o.total_minor'),
				new ExportFieldDefinition('currency_code', 'Currency', ExportFieldType::String, sqlExpression: 'o.currency_code'),
				new ExportFieldDefinition('item_count', 'Item Count', ExportFieldType::Int, filterable: false),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.created_at'),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$ordersTable = $this->support->resolveTable('ecommerce_orders');
		$where = ['o.site_id = :siteId'];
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
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s o WHERE %s', $ordersTable, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT o.id, o.order_number, o.state, o.customer_email, o.user_id, o.total_minor, o.currency_code, o.created_at
				 FROM %s o WHERE %s ORDER BY o.created_at DESC, o.id DESC LIMIT %d',
				$ordersTable,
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

		$orderIds = array_map(static fn (array $r): int => (int) $r['id'], $rawRows);
		$itemCounts = $this->batchCountItems($orderIds);

		$rows = [];
		foreach ($rawRows as $r) {
			$id = (int) $r['id'];
			$rows[] = [
				'id' => $id,
				'order_number' => (string) $r['order_number'],
				'state' => (string) $r['state'],
				'customer_email' => (string) $r['customer_email'],
				'user_id' => null !== $r['user_id'] ? (int) $r['user_id'] : null,
				'total_minor' => (int) $r['total_minor'],
				'currency_code' => (string) $r['currency_code'],
				'item_count' => $itemCounts[$id] ?? 0,
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_at'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}

	/**
	 * @param list<int> $orderIds
	 *
	 * @return array<int, int>
	 */
	private function batchCountItems(array $orderIds): array
	{
		if ([] === $orderIds) {
			return [];
		}

		$itemsTable = $this->support->resolveTable('ecommerce_order_items');
		$counts = [];
		foreach (array_chunk($orderIds, 2000) as $chunk) {
			$rows = $this->connection->fetchAllAssociative(
				sprintf('SELECT order_id, COUNT(*) AS cnt FROM %s WHERE order_id IN (:orderIds) GROUP BY order_id', $itemsTable),
				['orderIds' => $chunk],
				['orderIds' => ArrayParameterType::INTEGER],
			);
			foreach ($rows as $row) {
				$counts[(int) $row['order_id']] = (int) $row['cnt'];
			}
		}

		return $counts;
	}
}
