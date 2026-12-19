<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceCore\Event\StockAvailabilityChangedEvent;
use iikiti\Extension\EcommerceInventory\Entity\InventoryItem;
use iikiti\Extension\EcommerceInventory\Entity\InventoryLedgerEntry;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Concurrency-safe stock adjustment service using PostgreSQL transaction-scoped advisory locks
 * and post-commit StockAvailabilityChangedEvent dispatch.
 */
final class InventoryAdjustmentService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
	) {
	}

	public function adjust(
		int $siteId,
		int $warehouseId,
		int $variantId,
		int $delta,
		string $reason = 'manual_adjustment',
		?string $referenceType = null,
		?int $referenceId = null,
		string $actorType = 'user',
	): InventoryItem {
		if (0 === $delta) {
			throw new \InvalidArgumentException('Stock adjustment delta must be non-zero.');
		}

		$previousAvailable = 0;
		$newAvailable = 0;

		/** @var InventoryItem $item */
		$item = $this->entityManager->wrapInTransaction(function () use (
			$siteId,
			$warehouseId,
			$variantId,
			$delta,
			$reason,
			$referenceType,
			$referenceId,
			&$previousAvailable,
			&$newAvailable,
		): InventoryItem {
			$lockKey = sprintf('ecom_stock:%d:%d', $siteId, $variantId);
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => $lockKey],
			);

			$previousAvailable = $this->computeSiteAvailable($siteId, $variantId);

			/** @var InventoryItem|null $lockedItem */
			$lockedItem = $this->entityManager->createQueryBuilder()->
				select('i')->
				from(InventoryItem::class, 'i')->
				where('i.siteId = :siteId AND i.warehouseId = :warehouseId AND i.variantId = :variantId')->
				setParameter('siteId', $siteId)->
				setParameter('warehouseId', $warehouseId)->
				setParameter('variantId', $variantId)->
				getQuery()->
				setLockMode(LockMode::PESSIMISTIC_WRITE)->
				getOneOrNullResult();

			if (null === $lockedItem) {
				if ($delta < 0) {
					throw new \DomainException('Cannot decrement stock for an uninitialized inventory item.');
				}
				$lockedItem = new InventoryItem($siteId, $warehouseId, $variantId, 0);
				$this->entityManager->persist($lockedItem);
			}

			$lockedItem->adjustOnHand($delta);

			$this->entityManager->persist(new InventoryLedgerEntry(
				siteId: $siteId,
				warehouseId: $warehouseId,
				variantId: $variantId,
				delta: $delta,
				reason: $reason,
				referenceType: $referenceType,
				referenceId: $referenceId,
			));
			$this->entityManager->flush();

			$newAvailable = $this->computeSiteAvailable($siteId, $variantId);

			return $lockedItem;
		});

		$this->auditRecorder->record(
			summary: sprintf('Adjusted stock for variant #%d by %+d (%s)', $variantId, $delta, $reason),
			action: 'ecom_inventory_adjusted',
			objectType: 'ecommerce_inventory_items',
			objectId: $item->getId(),
			details: [
				'warehouse_id' => $warehouseId,
				'variant_id' => $variantId,
				'delta' => $delta,
				'reason' => $reason,
				'previous_available' => $previousAvailable,
				'new_available' => $newAvailable,
			],
			siteId: $siteId,
			actorType: $actorType,
		);

		if ($previousAvailable !== $newAvailable) {
			$this->eventDispatcher?->dispatch(new StockAvailabilityChangedEvent(
				siteId: $siteId,
				variantId: $variantId,
				previousAvailable: $previousAvailable,
				newAvailable: $newAvailable,
				reason: $reason,
			));
		}

		return $item;
	}

	public function getSiteAvailable(int $siteId, int $variantId): int
	{
		return $this->computeSiteAvailable($siteId, $variantId);
	}

	/**
	 * Batch-loads available stock per [warehouseId => [variantId => available]] in a single query.
	 *
	 * @param list<int> $warehouseIds
	 * @param list<int> $variantIds
	 *
	 * @return array<int, array<int, int>>
	 */
	public function getWarehouseAvailability(int $siteId, array $warehouseIds, array $variantIds): array
	{
		$warehouseIds = array_values(array_unique(array_filter(array_map('intval', $warehouseIds), static fn (int $id): bool => $id > 0)));
		$variantIds = array_values(array_unique(array_filter(array_map('intval', $variantIds), static fn (int $id): bool => $id > 0)));
		if ([] === $warehouseIds || [] === $variantIds) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$rows = $conn->fetchAllAssociative(
			'SELECT i.warehouse_id, i.variant_id, GREATEST(0, i.on_hand - i.reserved) AS available
			 FROM ecommerce_inventory_items i
			 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
			 WHERE i.site_id = :siteId
			   AND w.enabled = TRUE
			   AND i.warehouse_id IN (:warehouseIds)
			   AND i.variant_id IN (:variantIds)',
			[
				'siteId' => $siteId,
				'warehouseIds' => $warehouseIds,
				'variantIds' => $variantIds,
			],
			[
				'warehouseIds' => \Doctrine\DBAL\ArrayParameterType::INTEGER,
				'variantIds' => \Doctrine\DBAL\ArrayParameterType::INTEGER,
			],
		);

		$map = [];
		foreach ($rows as $row) {
			$wid = (int) $row['warehouse_id'];
			$vid = (int) $row['variant_id'];
			$map[$wid][$vid] = max(0, (int) $row['available']);
		}

		return $map;
	}

	private function computeSiteAvailable(int $siteId, int $variantId): int
	{
		$val = $this->entityManager->getConnection()->fetchOne(
			'SELECT COALESCE(SUM(GREATEST(0, i.on_hand - i.reserved)), 0)
			 FROM ecommerce_inventory_items i
			 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
			 WHERE i.site_id = :siteId AND i.variant_id = :variantId AND w.enabled = TRUE',
			['siteId' => $siteId, 'variantId' => $variantId],
		);

		return max(0, (int) $val);
	}
}
