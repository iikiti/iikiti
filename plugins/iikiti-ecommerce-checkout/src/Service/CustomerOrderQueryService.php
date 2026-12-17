<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Entity\ReturnRequest;
use iikiti\Extension\EcommerceCore\Contract\CustomerOrderHistoryProviderInterface;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;

/**
 * Customer-facing read queries for orders, order items, adjustments, RMAs, and digital entitlements.
 */
final readonly class CustomerOrderQueryService implements CustomerOrderHistoryProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private OrderModificationPolicy $modificationPolicy,
	) {
	}

	#[\Override]
	public function hasPlacedOrder(int $siteId, ?int $userId, ?string $customerEmailHash = null): bool
	{
		if (null === $userId) {
			return false;
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$count = (int) $conn->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s.ecommerce_orders WHERE site_id = :siteId AND user_id = :userId', $qSchema),
			['siteId' => $siteId, 'userId' => $userId],
		);

		return $count > 0;
	}

	/**
	 * @return array{items: list<array<string,mixed>>, total: int, page: int, limit: int}
	 */
	public function listOrders(int $siteId, int $userId, int $page = 1, int $limit = 20): array
	{
		$page = max(1, $page);
		$limit = max(1, min(50, $limit));
		$offset = ($page - 1) * $limit;

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

		$total = (int) $conn->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s.ecommerce_orders WHERE site_id = :siteId AND user_id = :userId', $qSchema),
			['siteId' => $siteId, 'userId' => $userId],
		);

		$rows = $conn->fetchAllAssociative(
			sprintf(
				'SELECT id, order_number, state, currency_code, total_minor, customer_email, created_at FROM %s.ecommerce_orders WHERE site_id = :siteId AND user_id = :userId ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset',
				$qSchema,
			),
			['siteId' => $siteId, 'userId' => $userId, 'limit' => $limit, 'offset' => $offset],
			['limit' => \Doctrine\DBAL\ParameterType::INTEGER, 'offset' => \Doctrine\DBAL\ParameterType::INTEGER],
		);

		if ([] === $rows) {
			return ['items' => [], 'total' => $total, 'page' => $page, 'limit' => $limit];
		}

		$orderIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
		$itemCounts = [];
		$itemRows = $conn->fetchAllAssociative(
			sprintf('SELECT order_id, SUM(quantity) AS total_qty FROM %s.ecommerce_order_items WHERE order_id IN (:ids) GROUP BY order_id', $qSchema),
			['ids' => $orderIds],
			['ids' => ArrayParameterType::INTEGER],
		);
		foreach ($itemRows as $itemRow) {
			$itemCounts[(int) $itemRow['order_id']] = (int) $itemRow['total_qty'];
		}

		$items = [];
		foreach ($rows as $row) {
			$id = (int) $row['id'];
			$items[] = [
				'id' => $id,
				'orderNumber' => (string) $row['order_number'],
				'state' => (string) $row['state'],
				'currencyCode' => (string) $row['currency_code'],
				'totalMinor' => (int) $row['total_minor'],
				'itemCount' => $itemCounts[$id] ?? 0,
				'createdAt' => (string) $row['created_at'],
			];
		}

		return ['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit];
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getOrderDetail(int $siteId, int $userId, string $orderNumber): ?array
	{
		$order = $this->entityManager->getRepository(Order::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
			'orderNumber' => $orderNumber,
		]);
		if (!$order instanceof Order || null === $order->getId()) {
			return null;
		}

		$orderId = $order->getId();
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

		$items = $conn->fetchAllAssociative(
			sprintf('SELECT id, variant_id, sku, title, quantity, unit_price_minor, total_minor FROM %s.ecommerce_order_items WHERE order_id = :orderId ORDER BY id ASC', $qSchema),
			['orderId' => $orderId],
		);
		$adjustments = $conn->fetchAllAssociative(
			sprintf('SELECT id, type, label, amount_minor FROM %s.ecommerce_order_adjustments WHERE order_id = :orderId ORDER BY id ASC', $qSchema),
			['orderId' => $orderId],
		);
		$entitlements = $conn->fetchAllAssociative(
			sprintf('SELECT id, asset_id, download_count, max_downloads, expires_at FROM %s.ecommerce_digital_entitlements WHERE site_id = :siteId AND order_id = :orderId AND user_id = :userId ORDER BY id ASC', $qSchema),
			['siteId' => $siteId, 'orderId' => $orderId, 'userId' => $userId],
		);
		$returns = $this->entityManager->getRepository(ReturnRequest::class)->findBy(
			['siteId' => $siteId, 'orderId' => $orderId],
			['createdAt' => 'DESC'],
		);

		$hasDigital = [] !== $entitlements;
		$hasDownloadedDigital = false;
		foreach ($entitlements as $ent) {
			if ((int) $ent['download_count'] > 0) {
				$hasDownloadedDigital = true;
				break;
			}
		}

		$canCancel = false;
		$settings = $this->entityManager->getRepository(StoreSettings::class)->findOneBy(['siteId' => $siteId]);
		if ($settings instanceof StoreSettings) {
			$canCancel = $this->modificationPolicy->canModify(
				$order,
				$settings,
				OrderModificationPolicy::ACTION_CANCEL,
				in_array($order->getState(), [Order::STATE_PARTIALLY_SHIPPED, Order::STATE_SHIPPED, Order::STATE_COMPLETED], true),
				$hasDigital,
				$hasDownloadedDigital,
			);
		}

		return [
			'id' => $orderId,
			'orderNumber' => $order->getOrderNumber(),
			'state' => $order->getState(),
			'currencyCode' => $order->getTotal()->currencyCode,
			'totalMinor' => $order->getTotal()->amountMinor,
			'customerEmail' => $order->getCustomerEmail(),
			'createdAt' => $order->getCreatedAt()->format(\DateTimeInterface::ATOM),
			'canCancel' => $canCancel,
			'items' => array_map(static fn (array $i): array => [
				'id' => (int) $i['id'],
				'variantId' => (int) $i['variant_id'],
				'sku' => (string) $i['sku'],
				'title' => (string) $i['title'],
				'quantity' => (int) $i['quantity'],
				'unitPriceMinor' => (int) $i['unit_price_minor'],
				'totalMinor' => (int) $i['total_minor'],
			], $items),
			'adjustments' => array_map(static fn (array $a): array => [
				'id' => (int) $a['id'],
				'type' => (string) $a['type'],
				'label' => (string) $a['label'],
				'amountMinor' => (int) $a['amount_minor'],
			], $adjustments),
			'downloads' => array_map(static fn (array $e): array => [
				'id' => (int) $e['id'],
				'assetId' => (int) $e['asset_id'],
				'downloadCount' => (int) $e['download_count'],
				'maxDownloads' => (int) $e['max_downloads'],
				'expiresAt' => $e['expires_at'],
			], $entitlements),
			'returns' => array_map(static fn (ReturnRequest $r): array => [
				'id' => $r->getId(),
				'state' => $r->getState(),
				'reason' => $r->getReason(),
				'createdAt' => $r->getCreatedAt()->format(\DateTimeInterface::ATOM),
			], $returns),
		];
	}
}
