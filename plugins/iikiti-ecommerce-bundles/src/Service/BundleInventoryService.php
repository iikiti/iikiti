<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\BundleSlot;
use iikiti\Extension\EcommerceBundles\Entity\OrderBundleSnapshot;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceCore\Event\StockAvailabilityChangedEvent;
use iikiti\Extension\EcommerceInventory\Entity\InventoryItem;
use iikiti\Extension\EcommerceInventory\Entity\InventoryLedgerEntry;
use iikiti\Extension\EcommerceInventory\Entity\StockReservation;
use iikiti\Extension\EcommerceInventory\Service\InventoryAdjustmentService;
use iikiti\Extension\EcommerceInventory\Service\InventoryReservationService;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Computes virtual bundle stock, performs deadlock-free sorted in-transaction
 * component reservations, and idempotently commits or restocks component inventory.
 */
final readonly class BundleInventoryService
{
	public const OWNER_TYPE_BUNDLE_ORDER = 'bundle_order';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private InventoryAdjustmentService $adjustmentService,
		private InventoryReservationService $reservationService,
		private AuditRecorder $auditRecorder,
		private ?EventDispatcherInterface $eventDispatcher = null,
	) {
	}

	/**
	 * @param list<array{slotId?: ?int, componentVariantId: int, quantityPerBundle: int}>|null $selectedComponents
	 */
	public function getAvailableBundleQuantity(
		int $siteId,
		ProductBundle $bundle,
		?array $selectedComponents = null,
		?int $warehouseId = null,
	): int {
		$bundleId = $bundle->getId();
		if (null === $bundleId) {
			return 0;
		}

		$requirements = [];
		if (null !== $selectedComponents && [] !== $selectedComponents) {
			foreach ($selectedComponents as $sel) {
				$vid = $sel['componentVariantId'];
				$qty = max(0, $sel['quantityPerBundle']);
				if ($vid > 0 && $qty > 0) {
					$requirements[$vid] = ($requirements[$vid] ?? 0) + $qty;
				}
			}
		} elseif (ProductBundle::TYPE_FIXED_KIT === $bundle->getBundleType()) {
			/** @var list<BundleComponent> $components */
			$components = $this->entityManager->getRepository(BundleComponent::class)->findBy([
				'bundleId' => $bundleId,
				'siteId' => $siteId,
			]);
			foreach ($components as $comp) {
				$vid = $comp->getComponentVariantId();
				$requirements[$vid] = ($requirements[$vid] ?? 0) + $comp->getQuantity();
			}
		} else {
			return $this->computeMixAndMatchAvailableQuantity($siteId, $bundleId, $warehouseId);
		}

		if ([] === $requirements) {
			return 0;
		}

		$variantIds = array_keys($requirements);
		/** @var list<ProductVariant> $variants */
		$variants = $this->entityManager->getRepository(ProductVariant::class)->findBy([
			'siteId' => $siteId,
			'id' => $variantIds,
		]);
		$byId = [];
		foreach ($variants as $v) {
			if (null !== $v->getId()) {
				$byId[$v->getId()] = $v;
			}
		}

		$warehouseMap = [];
		if (null !== $warehouseId && $warehouseId > 0) {
			$warehouseMap = $this->adjustmentService->getWarehouseAvailability($siteId, [$warehouseId], $variantIds)[$warehouseId] ?? [];
		}

		$minPossible = PHP_INT_MAX;
		$hasTrackedConstraint = false;

		foreach ($requirements as $variantId => $requiredQty) {
			$variant = $byId[$variantId] ?? null;
			if (null === $variant || !$variant->isEnabled()) {
				return 0;
			}
			if (!$variant->isTrackInventory() || $variant->isAllowBackorder()) {
				continue;
			}

			$hasTrackedConstraint = true;
			$available = null !== $warehouseId && $warehouseId > 0 ?
				($warehouseMap[$variantId] ?? 0) :
				$this->adjustmentService->getSiteAvailable($siteId, $variantId);

			$possible = intdiv(max(0, $available), $requiredQty);
			if ($possible < $minPossible) {
				$minPossible = $possible;
			}
			if (0 === $minPossible) {
				return 0;
			}
		}

		return $hasTrackedConstraint ? $minPossible : 999999;
	}

	/**
	 * Slot-aware virtual availability for mix-and-match bundles when no concrete
	 * component selection is supplied: each required slot must have at least
	 * minSelect in-stock options (or if no required slots, at least 1 option in stock).
	 */
	private function computeMixAndMatchAvailableQuantity(int $siteId, int $bundleId, ?int $warehouseId): int
	{
		/** @var list<BundleComponent> $components */
		$components = $this->entityManager->getRepository(BundleComponent::class)->findBy([
			'bundleId' => $bundleId,
			'siteId' => $siteId,
		]);
		if ([] === $components) {
			return 0;
		}

		$variantIds = array_values(array_unique(array_map(
			static fn (BundleComponent $c): int => $c->getComponentVariantId(),
			$components,
		)));
		/** @var list<ProductVariant> $variants */
		$variants = $this->entityManager->getRepository(ProductVariant::class)->findBy([
			'siteId' => $siteId,
			'id' => $variantIds,
		]);
		$byId = [];
		foreach ($variants as $v) {
			if (null !== $v->getId()) {
				$byId[$v->getId()] = $v;
			}
		}

		$warehouseMap = [];
		if (null !== $warehouseId && $warehouseId > 0) {
			$warehouseMap = $this->adjustmentService->getWarehouseAvailability($siteId, [$warehouseId], $variantIds)[$warehouseId] ?? [];
		}

		$possibleByComponent = [];
		foreach ($components as $comp) {
			$vid = $comp->getComponentVariantId();
			$variant = $byId[$vid] ?? null;
			if (null === $variant || !$variant->isEnabled()) {
				$possibleByComponent[] = ['slotId' => $comp->getSlotId(), 'possible' => 0];
				continue;
			}
			if (!$variant->isTrackInventory() || $variant->isAllowBackorder()) {
				$possibleByComponent[] = ['slotId' => $comp->getSlotId(), 'possible' => 999999];
				continue;
			}
			$available = null !== $warehouseId && $warehouseId > 0 ?
				($warehouseMap[$vid] ?? 0) :
				$this->adjustmentService->getSiteAvailable($siteId, $vid);
			$possibleByComponent[] = [
				'slotId' => $comp->getSlotId(),
				'possible' => intdiv(max(0, $available), max(1, $comp->getQuantity())),
			];
		}

		/** @var list<BundleSlot> $slots */
		$slots = $this->entityManager->getRepository(BundleSlot::class)->findBy([
			'bundleId' => $bundleId,
			'siteId' => $siteId,
		]);
		$requiredSlots = array_values(array_filter(
			$slots,
			static fn (BundleSlot $s): bool => $s->isRequired() && $s->getMinSelect() > 0,
		));

		if ([] === $requiredSlots) {
			$maxPossible = 0;
			foreach ($possibleByComponent as $entry) {
				if ($entry['possible'] > $maxPossible) {
					$maxPossible = $entry['possible'];
				}
			}

			return $maxPossible;
		}

		$minBundleQty = 999999;
		foreach ($requiredSlots as $slot) {
			$sid = $slot->getId();
			$slotPossibles = [];
			foreach ($possibleByComponent as $entry) {
				if ($entry['slotId'] === $sid && $entry['possible'] > 0) {
					$slotPossibles[] = $entry['possible'];
				}
			}
			if (count($slotPossibles) < $slot->getMinSelect()) {
				return 0;
			}
			rsort($slotPossibles, SORT_NUMERIC);
			// Bottleneck across the top minSelect available options in this slot.
			$slotLimit = $slotPossibles[$slot->getMinSelect() - 1];
			if ($slotLimit < $minBundleQty) {
				$minBundleQty = $slotLimit;
			}
		}

		return $minBundleQty;
	}

	/**
	 * Aggregates required quantities across all bundle lines in an order, sorts
	 * component_variant_id strictly ascending to prevent multi-SKU deadlocks,
	 * and invokes InventoryReservationService::reserveInCurrentTransaction().
	 *
	 * MUST be called inside an open caller DB transaction (never nested).
	 *
	 * @param array<int, int> $componentRequirements Map of [componentVariantId => totalRequiredQuantity]
	 *
	 * @return array{
	 *     byVariant: array<int, list<array{warehouseId: int, quantity: int, reservationId: ?int}>>,
	 *     transitions: list<array{siteId: int, variantId: int, previousAvailable: int, newAvailable: int, reason: string}>,
	 * }
	 */
	public function reserveComponentsInTransaction(
		int $siteId,
		int $orderId,
		array $componentRequirements,
	): array {
		$aggregated = [];
		foreach ($componentRequirements as $variantId => $qty) {
			$vid = $variantId;
			$q = $qty;
			if ($vid > 0 && $q > 0) {
				$aggregated[$vid] = ($aggregated[$vid] ?? 0) + $q;
			}
		}

		if ([] === $aggregated) {
			return ['byVariant' => [], 'transitions' => []];
		}

		// Strictly ascending sort guarantees deadlock-free advisory lock ordering.
		ksort($aggregated, SORT_NUMERIC);

		$variantIds = array_keys($aggregated);
		/** @var list<ProductVariant> $variants */
		$variants = $this->entityManager->getRepository(ProductVariant::class)->findBy([
			'siteId' => $siteId,
			'id' => $variantIds,
		]);
		$byId = [];
		foreach ($variants as $v) {
			if (null !== $v->getId()) {
				$byId[$v->getId()] = $v;
			}
		}

		$byVariant = [];
		$transitions = [];

		foreach ($aggregated as $variantId => $totalQty) {
			$variant = $byId[$variantId] ?? null;
			if (null === $variant || !$variant->isEnabled()) {
				throw new \DomainException(sprintf('Bundle component variant #%d is unavailable.', $variantId));
			}
			if (!$variant->isTrackInventory() || $variant->isAllowBackorder()) {
				$byVariant[$variantId] = [];
				continue;
			}

			$result = $this->reservationService->reserveInCurrentTransaction(
				siteId: $siteId,
				variantId: $variantId,
				quantity: $totalQty,
				ownerType: self::OWNER_TYPE_BUNDLE_ORDER,
				ownerId: $orderId,
				ttlSeconds: 3600,
			);

			$allocs = [];
			foreach ($result['reservations'] as $res) {
				$allocs[] = [
					'warehouseId' => $res->getWarehouseId(),
					'quantity' => $res->getQuantity(),
					'reservationId' => $res->getId(),
				];
			}
			$byVariant[$variantId] = $allocs;

			if ($result['previousAvailable'] !== $result['newAvailable']) {
				$transitions[] = [
					'siteId' => $result['siteId'],
					'variantId' => $result['variantId'],
					'previousAvailable' => $result['previousAvailable'],
					'newAvailable' => $result['newAvailable'],
					'reason' => $result['reason'],
				];
			}
		}

		return [
			'byVariant' => $byVariant,
			'transitions' => $transitions,
		];
	}

	/**
	 * Idempotently commits active component reservations for an order on payment capture
	 * inside a single atomic transaction and dispatches stock events post-commit.
	 */
	public function commitOrderComponents(int $siteId, int $orderId): void
	{
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $orderId): array {
			/** @var list<OrderBundleSnapshot> $snapshots */
			$snapshots = $this->entityManager->createQueryBuilder()->
				select('s')->
				from(OrderBundleSnapshot::class, 's')->
				where('s.siteId = :siteId AND s.orderId = :orderId')->
				setParameter('siteId', $siteId)->
				setParameter('orderId', $orderId)->
				getQuery()->
				setLockMode(LockMode::PESSIMISTIC_WRITE)->
				getResult();

			$snapshotIds = [];
			foreach ($snapshots as $snapshot) {
				if (OrderBundleSnapshot::STATE_RESERVED === $snapshot->getInventoryState()) {
					$snapshot->setInventoryState(OrderBundleSnapshot::STATE_DEDUCTED);
					$snapshotIds[] = (int) $snapshot->getId();
				}
			}
			if ([] === $snapshotIds) {
				return ['snapshotCount' => 0, 'reservationCount' => 0, 'transitions' => []];
			}

			/** @var list<StockReservation> $reservations */
			$reservations = $this->entityManager->getRepository(StockReservation::class)->findBy([
				'siteId' => $siteId,
				'ownerType' => self::OWNER_TYPE_BUNDLE_ORDER,
				'ownerId' => $orderId,
				'status' => StockReservation::STATUS_ACTIVE,
			]);
			usort($reservations, static fn (StockReservation $a, StockReservation $b): int => $a->getVariantId() <=> $b->getVariantId());

			$transitions = [];
			foreach ($reservations as $reservation) {
				$t = $this->reservationService->commitInCurrentTransaction(
					$reservation,
					reason: 'bundle_order_committed',
					referenceType: self::OWNER_TYPE_BUNDLE_ORDER,
					referenceId: $orderId,
				);
				if (null !== $t && $t['previousAvailable'] !== $t['newAvailable']) {
					$transitions[] = $t;
				}
			}

			$this->entityManager->flush();

			return [
				'snapshotCount' => count($snapshotIds),
				'reservationCount' => count($reservations),
				'transitions' => $transitions,
			];
		});

		if (0 === $result['snapshotCount']) {
			return;
		}

		foreach ($result['transitions'] as $t) {
			$this->eventDispatcher?->dispatch(new StockAvailabilityChangedEvent(
				siteId: $t['siteId'],
				variantId: $t['variantId'],
				previousAvailable: $t['previousAvailable'],
				newAvailable: $t['newAvailable'],
				reason: $t['reason'],
			));
		}

		$this->auditRecorder->record(
			summary: sprintf('Committed bundle component inventory for order #%d', $orderId),
			action: 'ecom_bundle_deducted',
			objectType: 'ecommerce_orders',
			objectId: $orderId,
			details: ['snapshot_count' => $result['snapshotCount'], 'reservation_count' => $result['reservationCount']],
			siteId: $siteId,
			actorType: 'system',
		);
	}

	/**
	 * Idempotently releases or restocks component inventory for a cancelled/refunded order
	 * inside a single atomic transaction and dispatches stock events post-commit.
	 */
	public function restockOrderComponents(int $siteId, int $orderId, string $reason = 'bundle_order_restocked'): void
	{
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $orderId, $reason): array {
			/** @var list<OrderBundleSnapshot> $snapshots */
			$snapshots = $this->entityManager->createQueryBuilder()->
				select('s')->
				from(OrderBundleSnapshot::class, 's')->
				where('s.siteId = :siteId AND s.orderId = :orderId')->
				setParameter('siteId', $siteId)->
				setParameter('orderId', $orderId)->
				getQuery()->
				setLockMode(LockMode::PESSIMISTIC_WRITE)->
				getResult();

			$snapshotCount = 0;
			foreach ($snapshots as $snapshot) {
				if (OrderBundleSnapshot::STATE_RESTOCKED === $snapshot->getInventoryState()) {
					continue;
				}
				++$snapshotCount;
				$snapshot->setInventoryState(OrderBundleSnapshot::STATE_RESTOCKED);
			}
			if (0 === $snapshotCount) {
				return ['snapshotCount' => 0, 'transitions' => []];
			}

			/** @var list<StockReservation> $reservations */
			$reservations = $this->entityManager->getRepository(StockReservation::class)->findBy([
				'siteId' => $siteId,
				'ownerType' => self::OWNER_TYPE_BUNDLE_ORDER,
				'ownerId' => $orderId,
			]);
			usort($reservations, static fn (StockReservation $a, StockReservation $b): int => $a->getVariantId() <=> $b->getVariantId());

			$conn = $this->entityManager->getConnection();
			$transitions = [];

			foreach ($reservations as $reservation) {
				if (StockReservation::STATUS_ACTIVE === $reservation->getStatus()) {
					$t = $this->reservationService->releaseInCurrentTransaction($reservation, $reason);
					if (null !== $t && $t['previousAvailable'] !== $t['newAvailable']) {
						$transitions[] = $t;
					}
				} elseif (StockReservation::STATUS_COMMITTED === $reservation->getStatus()) {
					$variantId = $reservation->getVariantId();
					$warehouseId = $reservation->getWarehouseId();
					$qty = $reservation->getQuantity();

					$conn->executeStatement(
						'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
						['lockKey' => sprintf('ecom_stock:%d:%d', $siteId, $variantId)],
					);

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
						setParameter('warehouseId', $warehouseId)->
						setParameter('variantId', $variantId)->
						getQuery()->
						setLockMode(LockMode::PESSIMISTIC_WRITE)->
						getOneOrNullResult();

					if (null === $item) {
						$item = new InventoryItem($siteId, $warehouseId, $variantId, 0);
						$this->entityManager->persist($item);
					}
					$item->adjustOnHand($qty);

					$this->entityManager->persist(new InventoryLedgerEntry(
						siteId: $siteId,
						warehouseId: $warehouseId,
						variantId: $variantId,
						delta: $qty,
						reason: $reason,
						referenceType: self::OWNER_TYPE_BUNDLE_ORDER,
						referenceId: $orderId,
					));

					$newAvailable = (int) $conn->fetchOne(
						'SELECT COALESCE(SUM(GREATEST(0, i.on_hand - i.reserved)), 0)
						 FROM ecommerce_inventory_items i
						 INNER JOIN ecommerce_warehouses w ON w.id = i.warehouse_id
						 WHERE i.site_id = :siteId AND i.variant_id = :variantId AND w.enabled = TRUE',
						['siteId' => $siteId, 'variantId' => $variantId],
					);

					if ($previousAvailable !== $newAvailable) {
						$transitions[] = [
							'siteId' => $siteId,
							'variantId' => $variantId,
							'previousAvailable' => $previousAvailable,
							'newAvailable' => $newAvailable,
							'reason' => $reason,
						];
					}
				}
			}

			$this->entityManager->flush();

			return ['snapshotCount' => $snapshotCount, 'transitions' => $transitions];
		});

		if (0 === $result['snapshotCount']) {
			return;
		}

		foreach ($result['transitions'] as $t) {
			$this->eventDispatcher?->dispatch(new StockAvailabilityChangedEvent(
				siteId: $t['siteId'],
				variantId: $t['variantId'],
				previousAvailable: $t['previousAvailable'],
				newAvailable: $t['newAvailable'],
				reason: $t['reason'],
			));
		}

		$this->auditRecorder->record(
			summary: sprintf('Restocked bundle component inventory for order #%d (%s)', $orderId, $reason),
			action: 'ecom_bundle_restocked',
			objectType: 'ecommerce_orders',
			objectId: $orderId,
			details: ['snapshot_count' => $result['snapshotCount'], 'reason' => $reason],
			siteId: $siteId,
			actorType: 'system',
		);
	}
}
