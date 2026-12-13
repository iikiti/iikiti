<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceCore\Event\StockAvailabilityChangedEvent;
use iikiti\Extension\EcommerceInventory\Entity\InventoryItem;
use iikiti\Extension\EcommerceInventory\Entity\InventoryLedgerEntry;
use iikiti\Extension\EcommerceInventory\Entity\StockReservation;
use iikiti\Extension\EcommerceInventory\Entity\Warehouse;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class InventoryReservationService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly InventoryAllocator $allocator,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
	) {
	}

	/**
	 * @return list<StockReservation>
	 */
	public function reserve(
		int $siteId,
		int $variantId,
		int $quantity,
		string $ownerType,
		int $ownerId,
		int $ttlSeconds = 900,
	): array {
		if ($quantity <= 0) {
			throw new \InvalidArgumentException('Reservation quantity must be positive.');
		}

		$expiresAt = new \DateTimeImmutable()->modify(sprintf('+%d seconds', max(60, min(86400, $ttlSeconds))));

		/** @var list<StockReservation> $reservations */
		$reservations = $this->entityManager->wrapInTransaction(function () use ($siteId, $variantId, $quantity, $ownerType, $ownerId, $expiresAt): array {
			$lockKey = sprintf('ecom_stock:%d:%d', $siteId, $variantId);
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => $lockKey],
			);

			/** @var list<Warehouse> $warehouses */
			$warehouses = $this->entityManager->getRepository(Warehouse::class)->findBy([
				'siteId' => $siteId,
				'enabled' => true,
			]);
			$priorities = [];
			foreach ($warehouses as $w) {
				$wid = $w->getId();
				if (null !== $wid) {
					$priorities[$wid] = $w->getPriority();
				}
			}

			/** @var list<InventoryItem> $items */
			$items = $this->entityManager->createQueryBuilder()->
				select('i')->
				from(InventoryItem::class, 'i')->
				where('i.siteId = :siteId AND i.variantId = :variantId')->
				setParameter('siteId', $siteId)->
				setParameter('variantId', $variantId)->
				getQuery()->
				setLockMode(LockMode::PESSIMISTIC_WRITE)->
				getResult();

			$byWarehouse = [];
			foreach ($items as $item) {
				if (isset($priorities[$item->getWarehouseId()])) {
					$byWarehouse[$item->getWarehouseId()] = $item;
				}
			}

			$allocations = $this->allocator->allocateFromItems(array_values($byWarehouse), $priorities, $quantity);
			$created = [];
			foreach ($allocations as $alloc) {
				$item = $byWarehouse[$alloc['warehouseId']];
				$item->reserve($alloc['quantity']);

				$reservation = new StockReservation(
					siteId: $siteId,
					warehouseId: $alloc['warehouseId'],
					variantId: $variantId,
					quantity: $alloc['quantity'],
					ownerType: $ownerType,
					ownerId: $ownerId,
					expiresAt: $expiresAt,
				);
				$this->entityManager->persist($reservation);

				$ledger = new InventoryLedgerEntry(
					siteId: $siteId,
					warehouseId: $alloc['warehouseId'],
					variantId: $variantId,
					delta: -$alloc['quantity'],
					reason: 'stock_reserved',
					referenceType: $ownerType,
					referenceId: $ownerId,
				);
				$this->entityManager->persist($ledger);
				$created[] = $reservation;
			}

			$this->entityManager->flush();

			return $created;
		});

		return $reservations;
	}

	public function release(StockReservation $reservation, string $reason = 'reservation_released'): void
	{
		$reservationId = $reservation->getId();
		if (null === $reservationId) {
			return;
		}

		$previousAvailable = 0;
		$newAvailable = 0;
		$released = false;
		$siteId = $reservation->getSiteId();
		$variantId = $reservation->getVariantId();

		$this->entityManager->wrapInTransaction(function () use ($reservationId, $reason, $siteId, $variantId, &$previousAvailable, &$newAvailable, &$released): void {
			$lockKey = sprintf('ecom_stock:%d:%d', $siteId, $variantId);
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => $lockKey],
			);

			/** @var StockReservation|null $lockedReservation */
			$lockedReservation = $this->entityManager->find(StockReservation::class, $reservationId, LockMode::PESSIMISTIC_WRITE);
			if (null === $lockedReservation || StockReservation::STATUS_ACTIVE !== $lockedReservation->getStatus()) {
				return;
			}

			$previousAvailable = (int) $this->entityManager->getConnection()->fetchOne(
				'SELECT COALESCE(SUM(GREATEST(0, i.on_hand - i.reserved)), 0)
				 FROM ecommerce_inventory_items i
				 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
				 WHERE i.site_id = :siteId AND i.variant_id = :variantId AND w.enabled = TRUE',
				['siteId' => $siteId, 'variantId' => $variantId],
			);

			/** @var InventoryItem|null $item */
			$item = $this->entityManager->createQueryBuilder()->
				select('i')->
				from(InventoryItem::class, 'i')->
				where('i.siteId = :siteId AND i.warehouseId = :warehouseId AND i.variantId = :variantId')->
				setParameter('siteId', $lockedReservation->getSiteId())->
				setParameter('warehouseId', $lockedReservation->getWarehouseId())->
				setParameter('variantId', $lockedReservation->getVariantId())->
				getQuery()->
				setLockMode(LockMode::PESSIMISTIC_WRITE)->
				getOneOrNullResult();

			if (null !== $item) {
				$item->releaseReservation($lockedReservation->getQuantity());
			}

			$lockedReservation->setStatus(
				'reservation_expired' === $reason ? StockReservation::STATUS_EXPIRED : StockReservation::STATUS_RELEASED
			);

			$this->entityManager->persist(new InventoryLedgerEntry(
				siteId: $lockedReservation->getSiteId(),
				warehouseId: $lockedReservation->getWarehouseId(),
				variantId: $lockedReservation->getVariantId(),
				delta: $lockedReservation->getQuantity(),
				reason: $reason,
				referenceType: $lockedReservation->getOwnerType(),
				referenceId: $lockedReservation->getOwnerId(),
			));
			$this->entityManager->flush();

			$newAvailable = (int) $this->entityManager->getConnection()->fetchOne(
				'SELECT COALESCE(SUM(GREATEST(0, i.on_hand - i.reserved)), 0)
				 FROM ecommerce_inventory_items i
				 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
				 WHERE i.site_id = :siteId AND i.variant_id = :variantId AND w.enabled = TRUE',
				['siteId' => $siteId, 'variantId' => $variantId],
			);
			$released = true;
		});

		if ($released && $previousAvailable !== $newAvailable) {
			$this->eventDispatcher?->dispatch(new StockAvailabilityChangedEvent(
				siteId: $siteId,
				variantId: $variantId,
				previousAvailable: max(0, $previousAvailable),
				newAvailable: max(0, $newAvailable),
				reason: $reason,
			));
		}
	}

	public function releaseExpired(?\DateTimeImmutable $now = null, int $limit = 100): int
	{
		$now ??= new \DateTimeImmutable();

		/** @var list<StockReservation> $expired */
		$expired = $this->entityManager->createQueryBuilder()->
			select('r')->
			from(StockReservation::class, 'r')->
			where('r.status = :status AND r.expiresAt <= :now')->
			setParameter('status', StockReservation::STATUS_ACTIVE)->
			setParameter('now', $now)->
			setMaxResults(max(1, min(500, $limit)))->
			getQuery()->
			getResult();

		$count = 0;
		foreach ($expired as $reservation) {
			$this->release($reservation, 'reservation_expired');
			++$count;
		}

		if ($count > 0) {
			$this->auditRecorder->record(
				summary: sprintf('Released %d expired stock reservations', $count),
				action: 'ecom_inventory_adjusted',
				objectType: 'ecommerce_stock_reservations',
				actorType: 'system',
			);
		}

		return $count;
	}
}
