<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Service;

use iikiti\Extension\EcommerceInventory\Entity\InventoryItem;

/**
 * Priority-ordered single-warehouse-first allocator with multi-warehouse split fallback.
 */
final class InventoryAllocator
{
	/**
	 * @param list<array{warehouseId: int, priority: int, available: int}> $candidates
	 *
	 * @return list<array{warehouseId: int, quantity: int}>
	 */
	public function allocate(array $candidates, int $requestedQuantity): array
	{
		if ($requestedQuantity <= 0) {
			throw new \InvalidArgumentException('Requested quantity must be positive.');
		}

		usort(
			$candidates,
			static function (array $a, array $b): int {
				$cmp = $b['priority'] <=> $a['priority'];

				return 0 !== $cmp ? $cmp : ($a['warehouseId'] <=> $b['warehouseId']);
			},
		);

		// Prefer a single warehouse that can fulfill the entire quantity.
		foreach ($candidates as $candidate) {
			if ($candidate['available'] >= $requestedQuantity) {
				return [['warehouseId' => $candidate['warehouseId'], 'quantity' => $requestedQuantity]];
			}
		}

		// Fall back to multi-warehouse split in priority order.
		$allocations = [];
		$remaining = $requestedQuantity;
		foreach ($candidates as $candidate) {
			if ($candidate['available'] <= 0) {
				continue;
			}
			$take = min($remaining, $candidate['available']);
			$allocations[] = ['warehouseId' => $candidate['warehouseId'], 'quantity' => $take];
			$remaining -= $take;
			if ($remaining <= 0) {
				break;
			}
		}

		if ($remaining > 0) {
			throw new \DomainException('Insufficient total stock across warehouses.');
		}

		return $allocations;
	}

	/**
	 * @param list<InventoryItem> $items
	 * @param array<int, int>     $warehousePriorities warehouseId => priority
	 *
	 * @return list<array{warehouseId: int, quantity: int}>
	 */
	public function allocateFromItems(array $items, array $warehousePriorities, int $requestedQuantity): array
	{
		$candidates = [];
		foreach ($items as $item) {
			$wid = $item->getWarehouseId();
			$candidates[] = [
				'warehouseId' => $wid,
				'priority' => $warehousePriorities[$wid] ?? 0,
				'available' => $item->getAvailable(),
			];
		}

		return $this->allocate($candidates, $requestedQuantity);
	}
}
