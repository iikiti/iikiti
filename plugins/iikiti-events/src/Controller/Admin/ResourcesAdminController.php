<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\ResourceAvailabilityRule;
use iikiti\Extension\Events\Entity\ResourceBlackout;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Repository\BookableResourceRepository;
use iikiti\Extension\Events\Service\EventsEcommerceBridge;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EventsBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/admin/events/resources')]
final class ResourcesAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly BookableResourceRepository $resourceRepository,
		private readonly EventsEcommerceBridge $ecommerceBridge,
		private readonly AuditRecorder $auditRecorder,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[Route('', name: 'api_admin_events_resources_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		/** @var list<BookableResource> $rows */
		$rows = $this->resourceRepository->findBy(['site' => $siteId]);

		return $this->json([
			'items' => array_map($this->serializeResource(...), $rows),
		]);
	}

	#[Route('/{resourceId}', name: 'api_admin_events_resources_get', requirements: ['resourceId' => '\d+'], methods: ['GET'])]
	public function getOne(int $resourceId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$resource = $this->entityManager->find(BookableResource::class, $resourceId);
		if (null === $resource || (int) $resource->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Resource not found.'], 404);
		}

		/** @var list<ResourceAvailabilityRule> $rules */
		$rules = $this->entityManager->getRepository(ResourceAvailabilityRule::class)->findBy(['siteId' => $siteId, 'resourceId' => $resourceId]);
		/** @var list<ResourceBlackout> $blackouts */
		$blackouts = $this->entityManager->getRepository(ResourceBlackout::class)->findBy(['siteId' => $siteId, 'resourceId' => $resourceId]);

		return $this->json(array_merge($this->serializeResource($resource), [
			'description' => $resource->getDescription(),
			'availability' => array_map(static fn (ResourceAvailabilityRule $r): array => [
				'id' => $r->getId(),
				'dayOfWeek' => $r->getDayOfWeek(),
				'startTime' => $r->getStartTime(),
				'endTime' => $r->getEndTime(),
				'minNoticeMin' => $r->getMinNoticeMin(),
				'maxAdvanceDays' => $r->getMaxAdvanceDays(),
				'enabled' => $r->isEnabled(),
			], $rules),
			'blackouts' => array_map(static fn (ResourceBlackout $b): array => [
				'id' => $b->getId(),
				'startAt' => $b->getStartAt()->format(\DateTimeInterface::ATOM),
				'endAt' => $b->getEndAt()->format(\DateTimeInterface::ATOM),
				'reason' => $b->getReason(),
			], $blackouts),
		]));
	}

	#[Route('', name: 'api_admin_events_resources_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		$slug = is_string($data['slug'] ?? null) ? strtolower(trim($data['slug'])) : '';
		$name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
		if ('' === $slug || '' === $name) {
			return $this->json(['error' => 'slug and name are required.'], 422);
		}

		$registryTable = $this->tableNames->resolve('events_resource_slug_registry');
		$existing = $this->entityManager->getConnection()->fetchOne(
			sprintf('SELECT resource_id FROM %s WHERE site_id = :siteId AND slug = :slug', $registryTable),
			['siteId' => $siteId, 'slug' => $slug],
		);
		if (false !== $existing) {
			return $this->json(['error' => 'A bookable resource with this slug already exists on this site.'], 409);
		}

		$resource = new BookableResource();
		$resource->setSiteId($siteId);
		$resource->setSlug($slug);
		$resource->setName($name);

		try {
			$this->applyResourcePayload($resource, $data);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($resource);
		$this->entityManager->flush();

		$this->entityManager->getConnection()->executeStatement(
			sprintf('INSERT INTO %s (site_id, slug, resource_id) VALUES (:siteId, :slug, :resourceId)', $registryTable),
			['siteId' => $siteId, 'slug' => $slug, 'resourceId' => $resource->getId()],
		);

		$this->auditRecorder->record(
			action: 'events_resource_created',
			summary: sprintf('Created bookable resource "%s" (%s)', $name, $slug),
			objectType: 'bookableresource',
			objectId: $resource->getId(),
			siteId: $siteId,
		);

		return $this->json(['id' => $resource->getId(), 'slug' => $resource->getSlug()], 201);
	}

	#[Route('/{resourceId}', name: 'api_admin_events_resources_update', requirements: ['resourceId' => '\d+'], methods: ['PUT'])]
	public function update(int $resourceId, Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$resource = $this->entityManager->find(BookableResource::class, $resourceId);
		if (null === $resource || (int) $resource->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Resource not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		try {
			if (is_string($data['name'] ?? null) && '' !== trim($data['name'])) {
				$resource->setName($data['name']);
			}
			$this->applyResourcePayload($resource, $data);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			action: 'events_resource_updated',
			summary: sprintf('Updated bookable resource "%s" (#%d)', $resource->getName(), $resourceId),
			objectType: 'bookableresource',
			objectId: $resourceId,
			siteId: $siteId,
		);

		return $this->json(['id' => $resourceId]);
	}

	#[Route('/{resourceId}', name: 'api_admin_events_resources_delete', requirements: ['resourceId' => '\d+'], methods: ['DELETE'])]
	public function delete(int $resourceId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$resource = $this->entityManager->find(BookableResource::class, $resourceId);
		if (null === $resource || (int) $resource->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Resource not found.'], 404);
		}

		$name = $resource->getName();
		$this->entityManager->remove($resource);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			action: 'events_resource_deleted',
			summary: sprintf('Deleted bookable resource "%s" (#%d)', $name, $resourceId),
			objectType: 'bookableresource',
			objectId: $resourceId,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	#[Route('/{resourceId}/sync-ecommerce', name: 'api_admin_events_resources_sync_ecommerce', requirements: ['resourceId' => '\d+'], methods: ['POST'])]
	public function syncEcommerce(int $resourceId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$resource = $this->entityManager->find(BookableResource::class, $resourceId);
		if (null === $resource || (int) $resource->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Resource not found.'], 404);
		}

		try {
			$variantId = $this->ecommerceBridge->syncResourceToCatalog($resource);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json(['resourceId' => $resourceId, 'ecommerceVariantId' => $variantId]);
	}

	#[Route('/{resourceId}/availability', name: 'api_admin_events_resources_add_availability', requirements: ['resourceId' => '\d+'], methods: ['POST'])]
	public function addAvailability(int $resourceId, Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$resource = $this->entityManager->find(BookableResource::class, $resourceId);
		if (null === $resource || (int) $resource->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Resource not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		try {
			$rule = new ResourceAvailabilityRule(
				siteId: $siteId,
				resourceId: $resourceId,
				dayOfWeek: (int) ($data['dayOfWeek'] ?? 1),
				startTime: (string) ($data['startTime'] ?? '09:00'),
				endTime: (string) ($data['endTime'] ?? '17:00'),
				minNoticeMin: (int) ($data['minNoticeMin'] ?? 60),
				maxAdvanceDays: (int) ($data['maxAdvanceDays'] ?? 90),
			);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($rule);
		$this->entityManager->flush();

		return $this->json(['id' => $rule->getId()], 201);
	}

	#[Route('/{resourceId}/availability/{ruleId}', name: 'api_admin_events_resources_delete_availability', requirements: ['resourceId' => '\d+', 'ruleId' => '\d+'], methods: ['DELETE'])]
	public function deleteAvailability(int $resourceId, int $ruleId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$rule = $this->entityManager->find(ResourceAvailabilityRule::class, $ruleId);
		if (null === $rule || $rule->getSiteId() !== $siteId || $rule->getResourceId() !== $resourceId) {
			return $this->json(['error' => 'Availability rule not found.'], 404);
		}

		$this->entityManager->remove($rule);
		$this->entityManager->flush();

		return $this->json(['deleted' => true]);
	}

	#[Route('/{resourceId}/blackouts', name: 'api_admin_events_resources_add_blackout', requirements: ['resourceId' => '\d+'], methods: ['POST'])]
	public function addBlackout(int $resourceId, Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$resource = $this->entityManager->find(BookableResource::class, $resourceId);
		if (null === $resource || (int) $resource->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Resource not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !isset($data['startAt'], $data['endAt'])) {
			return $this->json(['error' => 'startAt and endAt are required.'], 422);
		}

		try {
			$blackout = new ResourceBlackout(
				siteId: $siteId,
				resourceId: $resourceId,
				startAt: new \DateTimeImmutable((string) $data['startAt']),
				endAt: new \DateTimeImmutable((string) $data['endAt']),
				reason: is_string($data['reason'] ?? null) ? $data['reason'] : null,
			);
		} catch (\DateMalformedStringException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($blackout);
		$this->entityManager->flush();

		return $this->json(['id' => $blackout->getId()], 201);
	}

	#[Route('/{resourceId}/blackouts/{blackoutId}', name: 'api_admin_events_resources_delete_blackout', requirements: ['resourceId' => '\d+', 'blackoutId' => '\d+'], methods: ['DELETE'])]
	public function deleteBlackout(int $resourceId, int $blackoutId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$blackout = $this->entityManager->find(ResourceBlackout::class, $blackoutId);
		if (null === $blackout || $blackout->getSiteId() !== $siteId || $blackout->getResourceId() !== $resourceId) {
			return $this->json(['error' => 'Blackout not found.'], 404);
		}

		$this->entityManager->remove($blackout);
		$this->entityManager->flush();

		return $this->json(['deleted' => true]);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function applyResourcePayload(BookableResource $resource, array $data): void
	{
		if (is_string($data['description'] ?? null)) {
			$resource->setDescription($data['description']);
		}
		if (is_string($data['kind'] ?? null)) {
			$resource->setKind($data['kind']);
		}
		if (is_string($data['timezone'] ?? null) && '' !== $data['timezone']) {
			$resource->setTimezone($data['timezone']);
		}
		if (isset($data['slotDurationMin'])) {
			$resource->setSlotDurationMin((int) $data['slotDurationMin']);
		}
		if (isset($data['bufferBeforeMin'])) {
			$resource->setBufferBeforeMin((int) $data['bufferBeforeMin']);
		}
		if (isset($data['bufferAfterMin'])) {
			$resource->setBufferAfterMin((int) $data['bufferAfterMin']);
		}
		if (isset($data['capacity'])) {
			$resource->setCapacity((int) $data['capacity']);
		}
		if (isset($data['priceMinor'])) {
			$resource->setPriceMinor((int) $data['priceMinor']);
		}
		if (array_key_exists('depositMinor', $data)) {
			$resource->setDepositMinor(null === $data['depositMinor'] ? null : (int) $data['depositMinor']);
		}
		if (is_string($data['currencyCode'] ?? null)) {
			$resource->setCurrencyCode($data['currencyCode']);
		}
		if (array_key_exists('enabled', $data)) {
			$resource->setEnabled((bool) $data['enabled']);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeResource(BookableResource $r): array
	{
		return [
			'id' => $r->getId(),
			'slug' => $r->getSlug(),
			'name' => $r->getName(),
			'kind' => $r->getKind(),
			'timezone' => $r->getTimezone(),
			'slotDurationMin' => $r->getSlotDurationMin(),
			'bufferBeforeMin' => $r->getBufferBeforeMin(),
			'bufferAfterMin' => $r->getBufferAfterMin(),
			'capacity' => $r->getCapacity(),
			'priceMinor' => $r->getPriceMinor(),
			'depositMinor' => $r->getDepositMinor(),
			'currencyCode' => $r->getCurrencyCode(),
			'ecommerceVariantId' => $r->getEcommerceVariantId(),
			'enabled' => $r->isEnabled(),
		];
	}

	private function requireAuthorizedSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException('Site context is required.');
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) $site->getId();
		if ($siteId <= 0) {
			throw $this->createNotFoundException('Valid site context is required.');
		}
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			throw $this->createAccessDeniedException('Site management access required.');
		}

		return $siteId;
	}
}
