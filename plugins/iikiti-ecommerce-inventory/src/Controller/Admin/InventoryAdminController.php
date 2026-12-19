<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceInventory\Controller\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceInventory\EcommerceInventoryBundle;
use iikiti\Extension\EcommerceInventory\Entity\Warehouse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceInventoryBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/warehouses')]
final class InventoryAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_warehouses_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<Warehouse> $warehouses */
		$warehouses = $this->entityManager->getRepository(Warehouse::class)->findBy(['siteId' => $siteId], ['priority' => 'DESC']);

		return $this->json(array_map(static fn (Warehouse $w): array => [
			'id' => $w->getId(),
			'code' => $w->getCode(),
			'name' => $w->getName(),
			'priority' => $w->getPriority(),
			'enabled' => $w->isEnabled(),
			'businessLocationId' => $w->getBusinessLocationId(),
		], $warehouses));
	}

	#[Route('', name: 'api_admin_ecommerce_warehouses_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['code'] ?? null) || !is_string($data['name'] ?? null) || '' === trim($data['code']) || '' === trim($data['name'])) {
			return $this->json(['error' => 'Non-empty code and name are required.'], 422);
		}

		$warehouse = new Warehouse($siteId, $data['code'], $data['name']);
		if (array_key_exists('businessLocationId', $data)) {
			if (null !== $data['businessLocationId'] && (!is_int($data['businessLocationId']) || $data['businessLocationId'] <= 0)) {
				return $this->json(['error' => 'businessLocationId must be a positive integer or null.'], 422);
			}
			$warehouse->setBusinessLocationId($data['businessLocationId']);
		}
		if (array_key_exists('priority', $data) && is_int($data['priority'])) {
			$warehouse->setPriority($data['priority']);
		}
		if (array_key_exists('enabled', $data) && is_bool($data['enabled'])) {
			$warehouse->setEnabled($data['enabled']);
		}
		$this->entityManager->persist($warehouse);
		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => 'Warehouse code already exists for this site.'], 409);
		}

		$this->auditRecorder->record(
			summary: sprintf('Created warehouse "%s"', $warehouse->getName()),
			action: 'ecom_inventory_adjusted',
			objectType: 'ecommerce_warehouses',
			objectId: $warehouse->getId(),
			siteId: $siteId,
		);

		return $this->json([
			'id' => $warehouse->getId(),
			'code' => $warehouse->getCode(),
			'name' => $warehouse->getName(),
			'businessLocationId' => $warehouse->getBusinessLocationId(),
		], 201);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_ecommerce_warehouses_update', methods: ['PUT'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$warehouse = $this->entityManager->find(Warehouse::class, $id);
		if (!$warehouse instanceof Warehouse || $warehouse->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Warehouse not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		if (array_key_exists('businessLocationId', $data)) {
			if (null !== $data['businessLocationId'] && (!is_int($data['businessLocationId']) || $data['businessLocationId'] <= 0)) {
				return $this->json(['error' => 'businessLocationId must be a positive integer or null.'], 422);
			}
			$warehouse->setBusinessLocationId($data['businessLocationId']);
		}
		if (array_key_exists('priority', $data) && is_int($data['priority'])) {
			$warehouse->setPriority($data['priority']);
		}
		if (array_key_exists('enabled', $data) && is_bool($data['enabled'])) {
			$warehouse->setEnabled($data['enabled']);
		}

		$this->entityManager->flush();
		$this->auditRecorder->record(
			summary: sprintf('Updated warehouse "%s"', $warehouse->getName()),
			action: 'ecom_inventory_adjusted',
			objectType: 'ecommerce_warehouses',
			objectId: $warehouse->getId(),
			siteId: $siteId,
		);

		return $this->json([
			'id' => $warehouse->getId(),
			'code' => $warehouse->getCode(),
			'name' => $warehouse->getName(),
			'priority' => $warehouse->getPriority(),
			'enabled' => $warehouse->isEnabled(),
			'businessLocationId' => $warehouse->getBusinessLocationId(),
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
