<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceBopis\Entity\PickupOrder;
use iikiti\Extension\EcommerceCore\Contract\OrderModificationGuardInterface;

/**
 * Blocks customer self-cancel and address edits once a BOPIS pickup is ready or picked up.
 */
final class BopisOrderModificationGuard implements OrderModificationGuardInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function canModify(int $siteId, int $orderId, string $modificationType): ?string
	{
		$pickup = $this->entityManager->getRepository(PickupOrder::class)->findOneBy([
			'siteId' => $siteId,
			'orderId' => $orderId,
		]);
		if (!$pickup instanceof PickupOrder) {
			return null;
		}

		return match ($pickup->getState()) {
			PickupOrder::STATE_READY_FOR_PICKUP => 'pickup_already_ready',
			PickupOrder::STATE_PICKED_UP => 'pickup_already_completed',
			default => null,
		};
	}
}
