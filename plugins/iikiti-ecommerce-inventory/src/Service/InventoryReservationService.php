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

	/**
	 * Reserves stock inside an already-open caller transaction WITHOUT opening a
	 * nested wrapInTransaction() or calling flush(). Callers must flush inside the
	 * enclosing transaction and dispatch StockAvailabilityChangedEvent post-commit
	 * using the returned transition metadata.
	 *
	 * @return array{
	 *     reservations: list<StockReservation>,
	 *     siteId: int,
	 *     variantId: int,
	 *     previousAvailable: int,
	 *     newAvailable: int,
	 *     reason: string,
	 * }
	 */
	public function reserveInCurrentTransaction(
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
		$lockKey = sprintf('ecom_stock:%d:%d', $siteId, $variantId);
		$conn = $this->entityManager->getConnection();
		$conn->executeStatement(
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
		$previousAvailable = 0;
		foreach ($items as $item) {
			if (isset($priorities[$item->getWarehouseId()])) {
				$byWarehouse[$item->getWarehouseId()] = $item;
				$previousAvailable += $item->getAvailable();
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

			$this->entityManager->persist(new InventoryLedgerEntry(
				siteId: $siteId,
				warehouseId: $alloc['warehouseId'],
				variantId: $variantId,
				delta: -$alloc['quantity'],
				reason: 'stock_reserved',
				referenceType: $ownerType,
				referenceId: $ownerId,
			));
			$created[] = $reservation;
		}

		$newAvailable = max(0, $previousAvailable - $quantity);

		return [
			'reservations' => $created,
			'siteId' => $siteId,
			'variantId' => $variantId,
			'previousAvailable' => $previousAvailable,
			'newAvailable' => $newAvailable,
			'reason' => 'stock_reserved',
		];
	}

	/**
	 * Commits an active reservation inside an already-open caller transaction WITHOUT
	 * calling wrapInTransaction() or flush(). Returns transition metadata if committed,
	 * or null if already committed/non-active.
	 *
	 * @return array{siteId: int, variantId: int, previousAvailable: int, newAvailable: int, reason: string}|null
	 */
	public function commitInCurrentTransaction(
		StockReservation $reservation,
		string $reason = 'order_fulfilled',
		?string $referenceType = null,
		?int $referenceId = null,
	): ?array {
		$reservationId = $reservation->getId();
		if (null === $reservationId) {
			return null;
		}
		$siteId = $reservation->getSiteId();
		$variantId = $reservation->getVariantId();
		$conn = $this->entityManager->getConnection();
		$conn->executeStatement(
			'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
			['lockKey' => sprintf('ecom_stock:%d:%d', $siteId, $variantId)],
		);

		/** @var StockReservation|null $lockedReservation */
		$lockedReservation = $this->entityManager->find(StockReservation::class, $reservationId, LockMode::PESSIMISTIC_WRITE);
		if (null === $lockedReservation || StockReservation::STATUS_ACTIVE !== $lockedReservation->getStatus()) {
			return null;
		}

		$previousAvailable = (int) $conn->fetchOne(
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
			setParameter('siteId', $siteId)->
			setParameter('warehouseId', $lockedReservation->getWarehouseId())->
			setParameter('variantId', $variantId)->
			getQuery()->
			setLockMode(LockMode::PESSIMISTIC_WRITE)->
			getOneOrNullResult();

		if (null !== $item) {
			$item->releaseReservation($lockedReservation->getQuantity());
			$item->adjustOnHand(-$lockedReservation->getQuantity());
		}

		$lockedReservation->setStatus(StockReservation::STATUS_COMMITTED);
		$this->entityManager->persist(new InventoryLedgerEntry(
			siteId: $siteId,
			warehouseId: $lockedReservation->getWarehouseId(),
			variantId: $variantId,
			delta: -$lockedReservation->getQuantity(),
			reason: $reason,
			referenceType: $referenceType ?? $lockedReservation->getOwnerType(),
			referenceId: $referenceId ?? $lockedReservation->getOwnerId(),
		));

		$newAvailable = (int) $conn->fetchOne(
			'SELECT COALESCE(SUM(GREATEST(0, i.on_hand - i.reserved)), 0)
			 FROM ecommerce_inventory_items i
			 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
			 WHERE i.site_id = :siteId AND i.variant_id = :variantId AND w.enabled = TRUE',
			['siteId' => $siteId, 'variantId' => $variantId],
		);

		return [
			'siteId' => $siteId,
			'variantId' => $variantId,
			'previousAvailable' => $previousAvailable,
			'newAvailable' => $newAvailable,
			'reason' => $reason,
		];
	}

	/**
	 * Releases an active reservation inside an already-open caller transaction WITHOUT
	 * calling wrapInTransaction() or flush(). Returns transition metadata if released,
	 * or null if already released/non-active.
	 *
	 * @return array{siteId: int, variantId: int, previousAvailable: int, newAvailable: int, reason: string}|null
	 */
	public function releaseInCurrentTransaction(
		StockReservation $reservation,
		string $reason = 'reservation_released',
	): ?array {
		$reservationId = $reservation->getId();
		if (null === $reservationId) {
			return null;
		}
		$siteId = $reservation->getSiteId();
		$variantId = $reservation->getVariantId();
		$conn = $this->entityManager->getConnection();
		$conn->executeStatement(
			'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
			['lockKey' => sprintf('ecom_stock:%d:%d', $siteId, $variantId)],
		);

		/** @var StockReservation|null $lockedReservation */
		$lockedReservation = $this->entityManager->find(StockReservation::class, $reservationId, LockMode::PESSIMISTIC_WRITE);
		if (null === $lockedReservation || StockReservation::STATUS_ACTIVE !== $lockedReservation->getStatus()) {
			return null;
		}

		$previousAvailable = (int) $conn->fetchOne(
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
			setParameter('siteId', $siteId)->
			setParameter('warehouseId', $lockedReservation->getWarehouseId())->
			setParameter('variantId', $variantId)->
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
			siteId: $siteId,
			warehouseId: $lockedReservation->getWarehouseId(),
			variantId: $variantId,
			delta: $lockedReservation->getQuantity(),
			reason: $reason,
			referenceType: $lockedReservation->getOwnerType(),
			referenceId: $lockedReservation->getOwnerId(),
		));

		$newAvailable = (int) $conn->fetchOne(
			'SELECT COALESCE(SUM(GREATEST(0, i.on_hand - i.reserved)), 0)
			 FROM ecommerce_inventory_items i
			 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
			 WHERE i.site_id = :siteId AND i.variant_id = :variantId AND w.enabled = TRUE',
			['siteId' => $siteId, 'variantId' => $variantId],
		);

		return [
			'siteId' => $siteId,
			'variantId' => $variantId,
			'previousAvailable' => $previousAvailable,
			'newAvailable' => $newAvailable,
			'reason' => $reason,
		];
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

	/**
	 * Reserves stock from a specific enabled warehouse on the site.
	 *
	 * Pass an explicit $expiresAt for long-lived reservations (such as BOPIS pickups)
	 * so they are not clamped to the default 24-hour TTL ceiling.
	 */
	public function reserveAtWarehouse(
		int $siteId,
		int $warehouseId,
		int $variantId,
		int $quantity,
		string $ownerType,
		int $ownerId,
		int $ttlSeconds = 900,
		?\DateTimeImmutable $expiresAt = null,
	): StockReservation {
		if ($quantity <= 0) {
			throw new \InvalidArgumentException('Reservation quantity must be positive.');
		}

		$resolvedExpiresAt = $expiresAt ?? new \DateTimeImmutable()->modify(sprintf('+%d seconds', max(60, min(86400, $ttlSeconds))));

		$previousAvailable = 0;
		$newAvailable = 0;

		/** @var StockReservation $reservation */
		$reservation = $this->entityManager->wrapInTransaction(function () use (
			$siteId,
			$warehouseId,
			$variantId,
			$quantity,
			$ownerType,
			$ownerId,
			$resolvedExpiresAt,
			&$previousAvailable,
			&$newAvailable,
		): StockReservation {
			$lockKey = sprintf('ecom_stock:%d:%d', $siteId, $variantId);
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => $lockKey],
			);

			$previousAvailable = (int) $this->entityManager->getConnection()->fetchOne(
				'SELECT COALESCE(SUM(GREATEST(0, i.on_hand - i.reserved)), 0)
				 FROM ecommerce_inventory_items i
				 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
				 WHERE i.site_id = :siteId AND i.variant_id = :variantId AND w.enabled = TRUE',
				['siteId' => $siteId, 'variantId' => $variantId],
			);

			$warehouse = $this->entityManager->find(Warehouse::class, $warehouseId);
			if (!$warehouse instanceof Warehouse || $warehouse->getSiteId() !== $siteId || !$warehouse->isEnabled()) {
				throw new \DomainException(sprintf('Warehouse #%d is not enabled for site #%d.', $warehouseId, $siteId));
			}

			/** @var InventoryItem|null $item */
			$item = $this->entityManager->createQueryBuilder()->
				select('i')->
				from(InventoryItem::class, 'i')->
				where('i.siteId = :siteId AND i.warehouseId = :warehouseId AND i.variantId = :variantId')->
				setParameter('siteId', $siteId)->
				setParameter('warehouseId', $warehouseId)->
				setParameter('variantId', $variantId)->
				getQuery()->
				setLockMode(LockMode::PESSIMISTIC_WRITE)->
				getOneOrNullResult();

			if (null === $item || $item->getAvailable() < $quantity) {
				throw new \DomainException(sprintf('Insufficient available stock for variant #%d at warehouse #%d.', $variantId, $warehouseId));
			}

			$item->reserve($quantity);

			$reservation = new StockReservation(
				siteId: $siteId,
				warehouseId: $warehouseId,
				variantId: $variantId,
				quantity: $quantity,
				ownerType: $ownerType,
				ownerId: $ownerId,
				expiresAt: $resolvedExpiresAt,
			);
			$this->entityManager->persist($reservation);

			$this->entityManager->persist(new InventoryLedgerEntry(
				siteId: $siteId,
				warehouseId: $warehouseId,
				variantId: $variantId,
				delta: -$quantity,
				reason: 'stock_reserved',
				referenceType: $ownerType,
				referenceId: $ownerId,
			));
			$this->entityManager->flush();

			$newAvailable = (int) $this->entityManager->getConnection()->fetchOne(
				'SELECT COALESCE(SUM(GREATEST(0, i.on_hand - i.reserved)), 0)
				 FROM ecommerce_inventory_items i
				 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
				 WHERE i.site_id = :siteId AND i.variant_id = :variantId AND w.enabled = TRUE',
				['siteId' => $siteId, 'variantId' => $variantId],
			);

			return $reservation;
		});

		if ($previousAvailable !== $newAvailable) {
			$this->eventDispatcher?->dispatch(new StockAvailabilityChangedEvent(
				siteId: $siteId,
				variantId: $variantId,
				previousAvailable: max(0, $previousAvailable),
				newAvailable: max(0, $newAvailable),
				reason: 'stock_reserved',
			));
		}

		return $reservation;
	}

	/**
	 * Idempotently commits an active reservation, decrementing both reserved and onHand.
	 */
	public function commitReservation(
		StockReservation $reservation,
		string $reason = 'order_fulfilled',
		?string $referenceType = null,
		?int $referenceId = null,
	): void {
		$reservationId = $reservation->getId();
		if (null === $reservationId) {
			return;
		}

		$siteId = $reservation->getSiteId();
		$variantId = $reservation->getVariantId();
		$previousAvailable = 0;
		$newAvailable = 0;
		$committed = false;

		$this->entityManager->wrapInTransaction(function () use (
			$reservationId,
			$reason,
			$referenceType,
			$referenceId,
			$siteId,
			$variantId,
			&$previousAvailable,
			&$newAvailable,
			&$committed,
		): void {
			$lockKey = sprintf('ecom_stock:%d:%d', $siteId, $variantId);
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => $lockKey],
			);

			/** @var StockReservation|null $lockedReservation */
			$lockedReservation = $this->entityManager->find(StockReservation::class, $reservationId, LockMode::PESSIMISTIC_WRITE);
			if (null === $lockedReservation) {
				return;
			}
			if (StockReservation::STATUS_COMMITTED === $lockedReservation->getStatus()) {
				return;
			}
			if (StockReservation::STATUS_ACTIVE !== $lockedReservation->getStatus()) {
				throw new \DomainException(sprintf('Cannot commit reservation #%d in status "%s".', $reservationId, $lockedReservation->getStatus()));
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
				$qty = $lockedReservation->getQuantity();
				$item->releaseReservation($qty);
				$item->adjustOnHand(-$qty);
			}

			$lockedReservation->setStatus(StockReservation::STATUS_COMMITTED);

			$this->entityManager->persist(new InventoryLedgerEntry(
				siteId: $lockedReservation->getSiteId(),
				warehouseId: $lockedReservation->getWarehouseId(),
				variantId: $lockedReservation->getVariantId(),
				delta: -$lockedReservation->getQuantity(),
				reason: $reason,
				referenceType: $referenceType ?? $lockedReservation->getOwnerType(),
				referenceId: $referenceId ?? $lockedReservation->getOwnerId(),
			));
			$this->entityManager->flush();

			$newAvailable = (int) $this->entityManager->getConnection()->fetchOne(
				'SELECT COALESCE(SUM(GREATEST(0, i.on_hand - i.reserved)), 0)
				 FROM ecommerce_inventory_items i
				 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
				 WHERE i.site_id = :siteId AND i.variant_id = :variantId AND w.enabled = TRUE',
				['siteId' => $siteId, 'variantId' => $variantId],
			);
			$committed = true;
		});

		if ($committed && $previousAvailable !== $newAvailable) {
			$this->eventDispatcher?->dispatch(new StockAvailabilityChangedEvent(
				siteId: $siteId,
				variantId: $variantId,
				previousAvailable: max(0, $previousAvailable),
				newAvailable: max(0, $newAvailable),
				reason: $reason,
			));
		}
	}

	public function extendOwnerExpiry(int $siteId, string $ownerType, int $ownerId, \DateTimeImmutable $newExpiresAt): int
	{
		return (int) $this->entityManager->getConnection()->executeStatement(
			'UPDATE ecommerce_stock_reservations
			 SET expires_at = :expiresAt
			 WHERE site_id = :siteId AND owner_type = :ownerType AND owner_id = :ownerId AND status = :status',
			[
				'expiresAt' => $newExpiresAt->format('Y-m-d H:i:sP'),
				'siteId' => $siteId,
				'ownerType' => $ownerType,
				'ownerId' => $ownerId,
				'status' => StockReservation::STATUS_ACTIVE,
			],
		);
	}

	public function releaseExpired(?\DateTimeImmutable $now = null, int $limit = 100): int
	{
		$now ??= new \DateTimeImmutable();

		// BOPIS pickup reservations are exclusively expired by ExpireUnclaimedPickupsTask.
		/** @var list<StockReservation> $expired */
		$expired = $this->entityManager->createQueryBuilder()->
			select('r')->
			from(StockReservation::class, 'r')->
			where('r.status = :status AND r.expiresAt <= :now AND r.ownerType <> :bopisOwner')->
			setParameter('status', StockReservation::STATUS_ACTIVE)->
			setParameter('now', $now)->
			setParameter('bopisOwner', 'bopis_pickup')->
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
