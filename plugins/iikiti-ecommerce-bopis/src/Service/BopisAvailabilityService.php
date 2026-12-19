<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;
use iikiti\Extension\EcommerceBopis\Entity\BopisLocationConfig;
use iikiti\Extension\EcommerceBopis\Entity\PickupOrder;
use iikiti\Extension\EcommerceCore\Schedule\StoreHoursEvaluator;
use iikiti\Extension\EcommerceInventory\Service\InventoryAdjustmentService;

/**
 * Batch-computes per-location BOPIS stock availability and capacity-filtered pickup slots.
 */
final class BopisAvailabilityService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly BusinessLocationRepository $locationRepository,
		private readonly InventoryAdjustmentService $inventoryAdjustmentService,
		private readonly BopisScheduleResolver $scheduleResolver,
		private readonly StoreHoursEvaluator $hoursEvaluator,
	) {
	}

	/**
	 * @param list<array{variantId: int, quantity: int}> $items
	 *
	 * @return list<array<string, mixed>>
	 */
	public function getAvailableLocations(int $siteId, array $items, ?\DateTimeImmutable $now = null): array
	{
		$now ??= new \DateTimeImmutable();

		/** @var list<BopisLocationConfig> $configs */
		$configs = $this->entityManager->getRepository(BopisLocationConfig::class)->findBy([
			'siteId' => $siteId,
			'pickupEnabled' => true,
		]);
		if ([] === $configs) {
			return [];
		}

		$locationIds = [];
		$warehouseIds = [];
		foreach ($configs as $config) {
			if (null === $config->getWarehouseId()) {
				continue;
			}
			$locationIds[] = $config->getBusinessLocationId();
			$warehouseIds[] = $config->getWarehouseId();
		}
		if ([] === $locationIds || [] === $warehouseIds) {
			return [];
		}

		$locations = $this->locationRepository->findBy(['id' => array_values(array_unique($locationIds))]);
		$locationsById = [];
		foreach ($locations as $loc) {
			if ($loc instanceof BusinessLocation && (int) $loc->getSiteId() === $siteId && null !== $loc->getId()) {
				$locationsById[(int) $loc->getId()] = $loc;
			}
		}

		$variantIds = array_values(array_unique(array_map(static fn (array $i): int => (int) $i['variantId'], $items)));
		$availabilityMap = $this->inventoryAdjustmentService->getWarehouseAvailability($siteId, $warehouseIds, $variantIds);
		$slotCounts = $this->countBookedSlots($siteId, array_values(array_unique($locationIds)), $now);

		$results = [];
		foreach ($configs as $config) {
			$locId = $config->getBusinessLocationId();
			$wid = $config->getWarehouseId();
			$location = $locationsById[$locId] ?? null;
			if (null === $location || null === $wid) {
				continue;
			}

			$stockByVariant = $availabilityMap[$wid] ?? [];
			$inStockCount = 0;
			$lineAvailability = [];
			foreach ($items as $item) {
				$vid = (int) $item['variantId'];
				$qty = (int) $item['quantity'];
				$avail = (int) ($stockByVariant[$vid] ?? 0);
				if ($avail >= $qty) {
					++$inStockCount;
				}
				$lineAvailability[] = [
					'variantId' => $vid,
					'requested' => $qty,
					'available' => $avail,
				];
			}

			$totalLines = count($items);
			$stockStatus = match (true) {
				0 === $totalLines || $inStockCount === $totalLines => 'in_stock',
				$inStockCount > 0 => 'partial',
				default => 'out_of_stock',
			};

			$slots = [];
			if ('in_stock' === $stockStatus) {
				$schedule = $this->scheduleResolver->resolveForLocation($siteId, $config, $location);
				$earliest = $now->modify(sprintf('+%d minutes', $config->getPrepLeadTimeMinutes()));
				$until = $now->modify(sprintf('+%d days', $config->getMaxAdvanceDays()));
				$rawSlots = $this->hoursEvaluator->generateSlots($schedule, $earliest, $until, $config->getPickupSlotDurationMinutes());
				$maxPerSlot = $config->getMaxOrdersPerSlot();

				foreach ($rawSlots as $slot) {
					$ts = $slot->start->getTimestamp();
					$booked = (int) ($slotCounts[$locId][$ts] ?? 0);
					if (null !== $maxPerSlot && $booked >= $maxPerSlot) {
						continue;
					}
					$slots[] = [
						'start' => $slot->start->format(\DateTimeInterface::ATOM),
						'end' => $slot->end->format(\DateTimeInterface::ATOM),
						'remainingCapacity' => null !== $maxPerSlot ? max(0, $maxPerSlot - $booked) : null,
					];
					// Cap returned slots per location to keep checkout payloads fast.
					if (count($slots) >= 64) {
						break;
					}
				}
			}

			$results[] = [
				'businessLocationId' => $locId,
				'locationName' => $location->getLocationName(),
				'address' => $location->getAddress(),
				'geo' => $location->getGeo(),
				'pickupFeeMinor' => $config->getPickupFeeMinor(),
				'prepLeadTimeMinutes' => $config->getPrepLeadTimeMinutes(),
				'pickupInstructions' => $config->getPickupInstructions(),
				'stockStatus' => $stockStatus,
				'lineAvailability' => $lineAvailability,
				'slots' => $slots,
			];
		}

		return $results;
	}

	/**
	 * @param list<int> $locationIds
	 *
	 * @return array<int, array<int, int>> [businessLocationId => [slotStartTimestamp => count]]
	 */
	private function countBookedSlots(int $siteId, array $locationIds, \DateTimeImmutable $from): array
	{
		if ([] === $locationIds) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$rows = $conn->fetchAllAssociative(
			sprintf(
				'SELECT business_location_id, pickup_window_start, COUNT(*) AS cnt
				 FROM %s.ecommerce_bopis_pickups
				 WHERE site_id = :siteId
				   AND business_location_id IN (:locIds)
				   AND pickup_window_start >= :from
				   AND state IN (:activeStates)
				 GROUP BY business_location_id, pickup_window_start',
				$qSchema,
			),
			[
				'siteId' => $siteId,
				'locIds' => $locationIds,
				'from' => $from->format('Y-m-d H:i:sP'),
				'activeStates' => [
					PickupOrder::STATE_PENDING,
					PickupOrder::STATE_PREPARING,
					PickupOrder::STATE_READY_FOR_PICKUP,
				],
			],
			[
				'locIds' => ArrayParameterType::INTEGER,
				'activeStates' => ArrayParameterType::STRING,
			],
		);

		$map = [];
		foreach ($rows as $row) {
			$locId = (int) $row['business_location_id'];
			$ts = new \DateTimeImmutable((string) $row['pickup_window_start'])->getTimestamp();
			$map[$locId][$ts] = (int) $row['cnt'];
		}

		return $map;
	}
}
