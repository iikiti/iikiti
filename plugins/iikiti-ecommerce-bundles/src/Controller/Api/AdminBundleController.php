<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\BundleSlot;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceBundles\Service\BundleInventoryService;
use iikiti\Extension\EcommerceBundles\Service\BundleService;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceBundlesBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/bundles')]
final class AdminBundleController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly BundleService $bundleService,
		private readonly BundleInventoryService $bundleInventoryService,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_bundles_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<ProductBundle> $bundles */
		$bundles = $this->entityManager->getRepository(ProductBundle::class)->findBy(
			['siteId' => $siteId],
			['id' => 'DESC'],
		);

		$out = [];
		foreach ($bundles as $bundle) {
			$row = $bundle->toArray();
			$row['availableQuantity'] = $this->bundleInventoryService->getAvailableBundleQuantity($siteId, $bundle);
			$out[] = $row;
		}

		return $this->json(['bundles' => $out]);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_ecommerce_bundles_get', methods: ['GET'])]
	public function getOne(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$bundle = $this->entityManager->find(ProductBundle::class, $id);
		if (!$bundle instanceof ProductBundle || $bundle->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Bundle not found.'], 404);
		}

		$hydrated = $this->bundleService->loadHydrated($bundle);
		$bundleData = $bundle->toArray();
		$bundleData['availableQuantity'] = $this->bundleInventoryService->getAvailableBundleQuantity($siteId, $bundle);

		return $this->json([
			'bundle' => $bundleData,
			'slots' => array_map(static fn (BundleSlot $s): array => $s->toArray(), $hydrated['slots']),
			'components' => array_map(static fn (BundleComponent $c): array => $c->toArray(), $hydrated['components']),
		]);
	}

	#[Route('', name: 'api_admin_ecommerce_bundles_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		try {
			$bundle = $this->bundleService->saveBundle($siteId, $payload);
		} catch (\DomainException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		return $this->json(['bundle' => $bundle->toArray()], 201);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_ecommerce_bundles_update', methods: ['PUT', 'PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$bundle = $this->entityManager->find(ProductBundle::class, $id);
		if (!$bundle instanceof ProductBundle || $bundle->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Bundle not found.'], 404);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		try {
			$updated = $this->bundleService->saveBundle($siteId, $payload, $bundle);
		} catch (\DomainException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		return $this->json(['bundle' => $updated->toArray()]);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_ecommerce_bundles_delete', methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$bundle = $this->entityManager->find(ProductBundle::class, $id);
		if (!$bundle instanceof ProductBundle || $bundle->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Bundle not found.'], 404);
		}

		$this->bundleService->deleteBundle($siteId, $bundle);

		return $this->json(['ok' => true]);
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException('No active site.');
		}
		$siteId = SiteRegistry::getCurrent()->getId();
		if (null === $siteId || $siteId <= 0) {
			throw $this->createNotFoundException('No active site.');
		}

		return (int) $siteId;
	}
}
