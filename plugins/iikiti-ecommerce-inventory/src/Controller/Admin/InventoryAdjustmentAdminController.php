<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Controller\Admin;

use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceInventory\EcommerceInventoryBundle;
use iikiti\Extension\EcommerceInventory\Service\InventoryAdjustmentService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceInventoryBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/inventory')]
final class InventoryAdjustmentAdminController extends AbstractController
{
	public function __construct(
		private readonly InventoryAdjustmentService $adjustmentService,
	) {
	}

	#[Route('/adjust', name: 'api_admin_ecommerce_inventory_adjust', methods: ['POST'])]
	public function adjust(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (
			!is_array($data) ||
			!is_int($data['warehouseId'] ?? null) ||
			!is_int($data['variantId'] ?? null) ||
			!is_int($data['delta'] ?? null) ||
			0 === $data['delta']
		) {
			return $this->json(['error' => 'warehouseId, variantId, and non-zero integer delta are required.'], 422);
		}

		$reason = is_string($data['reason'] ?? null) && '' !== trim($data['reason']) ?
			substr(trim($data['reason']), 0, 64) :
			'manual_adjustment';

		try {
			$item = $this->adjustmentService->adjust(
				siteId: $siteId,
				warehouseId: $data['warehouseId'],
				variantId: $data['variantId'],
				delta: $data['delta'],
				reason: $reason,
			);
		} catch (\DomainException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		return $this->json([
			'id' => $item->getId(),
			'warehouseId' => $item->getWarehouseId(),
			'variantId' => $item->getVariantId(),
			'onHand' => $item->getOnHand(),
			'reserved' => $item->getReserved(),
			'available' => $item->getAvailable(),
		]);
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}
}
