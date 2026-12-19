<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;
use iikiti\Extension\EcommerceBopis\Entity\BopisLocationConfig;
use iikiti\Extension\EcommerceBopis\Service\BopisScheduleResolver;
use iikiti\Extension\EcommerceCore\Schedule\StoreHoursEvaluator;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleDefinition;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleValidator;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceInventory\Entity\Warehouse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceBopisBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/bopis/locations')]
final class BopisLocationAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly BusinessLocationRepository $locationRepository,
		private readonly BopisScheduleResolver $scheduleResolver,
		private readonly StoreScheduleValidator $scheduleValidator,
		private readonly StoreHoursEvaluator $hoursEvaluator,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_bopis_locations_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$locations = $this->locationRepository->findForSite($siteId);
		/** @var list<BopisLocationConfig> $configs */
		$configs = $this->entityManager->getRepository(BopisLocationConfig::class)->findBy(['siteId' => $siteId]);
		$byLocId = [];
		foreach ($configs as $c) {
			$byLocId[$c->getBusinessLocationId()] = $c;
		}

		$out = [];
		foreach ($locations as $loc) {
			if (!$loc instanceof BusinessLocation || null === $loc->getId()) {
				continue;
			}
			$id = (int) $loc->getId();
			$cfg = $byLocId[$id] ?? null;
			$out[] = [
				'businessLocationId' => $id,
				'locationName' => $loc->getLocationName(),
				'branchCode' => $loc->getBranchCode(),
				'address' => $loc->getAddress(),
				'timezone' => $loc->getTimezone(),
				'config' => $cfg?->toArray() ?? new BopisLocationConfig($siteId, $id)->toArray(),
			];
		}

		return $this->json(['locations' => $out]);
	}

	#[Route('/{businessLocationId<\d+>}', name: 'api_admin_ecommerce_bopis_locations_save', methods: ['PUT'])]
	public function save(int $businessLocationId, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$location = $this->locationRepository->find($businessLocationId);
		if (!$location instanceof BusinessLocation || (int) $location->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Business location not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$config = $this->entityManager->getRepository(BopisLocationConfig::class)->findOneBy([
			'siteId' => $siteId,
			'businessLocationId' => $businessLocationId,
		]);
		if (!$config instanceof BopisLocationConfig) {
			$config = new BopisLocationConfig($siteId, $businessLocationId);
			$this->entityManager->persist($config);
		}

		if (array_key_exists('warehouseId', $data)) {
			if (null !== $data['warehouseId']) {
				if (!is_int($data['warehouseId']) || $data['warehouseId'] <= 0) {
					return $this->json(['error' => 'warehouseId must be a positive integer or null.'], 422);
				}
				$warehouse = $this->entityManager->find(Warehouse::class, $data['warehouseId']);
				if (!$warehouse instanceof Warehouse || $warehouse->getSiteId() !== $siteId) {
					return $this->json(['error' => 'Warehouse not found for this site.'], 404);
				}
			}
			$config->setWarehouseId($data['warehouseId']);
		}
		if (array_key_exists('pickupEnabled', $data) && is_bool($data['pickupEnabled'])) {
			$config->setPickupEnabled($data['pickupEnabled']);
		}
		if (array_key_exists('posEnabled', $data) && is_bool($data['posEnabled'])) {
			$config->setPosEnabled($data['posEnabled']);
		}
		if (array_key_exists('prepLeadTimeMinutes', $data) && is_int($data['prepLeadTimeMinutes'])) {
			$config->setPrepLeadTimeMinutes($data['prepLeadTimeMinutes']);
		}
		if (array_key_exists('pickupSlotDurationMinutes', $data) && is_int($data['pickupSlotDurationMinutes'])) {
			$config->setPickupSlotDurationMinutes($data['pickupSlotDurationMinutes']);
		}
		if (array_key_exists('maxOrdersPerSlot', $data)) {
			$config->setMaxOrdersPerSlot(is_int($data['maxOrdersPerSlot']) ? $data['maxOrdersPerSlot'] : null);
		}
		if (array_key_exists('maxAdvanceDays', $data) && is_int($data['maxAdvanceDays'])) {
			$config->setMaxAdvanceDays($data['maxAdvanceDays']);
		}
		if (array_key_exists('pickupHoldDays', $data) && is_int($data['pickupHoldDays'])) {
			$config->setPickupHoldDays($data['pickupHoldDays']);
		}
		if (array_key_exists('pickupFeeMinor', $data) && is_int($data['pickupFeeMinor'])) {
			$config->setPickupFeeMinor($data['pickupFeeMinor']);
		}
		if (array_key_exists('pickupInstructions', $data)) {
			$config->setPickupInstructions(is_string($data['pickupInstructions']) ? $data['pickupInstructions'] : null);
		}
		if (array_key_exists('pickupHoursOverride', $data)) {
			if (null === $data['pickupHoursOverride']) {
				$config->setPickupHoursOverrideJson(null);
			} elseif (is_array($data['pickupHoursOverride'])) {
				$definition = StoreScheduleDefinition::fromArray($data['pickupHoursOverride'], $location->getTimezone() ?? 'UTC');
				$errors = $this->scheduleValidator->validate($definition);
				if ([] !== $errors) {
					return $this->json(['error' => 'Invalid pickup hours override.', 'details' => $errors], 422);
				}
				$config->setPickupHoursOverrideJson($definition->toArray());
			} else {
				return $this->json(['error' => 'pickupHoursOverride must be an object or null.'], 422);
			}
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated BOPIS configuration for location "%s"', $location->getLocationName()),
			action: 'ecom_bopis_config_saved',
			objectType: 'ecommerce_bopis_locations',
			objectId: $config->getId(),
			siteId: $siteId,
		);

		return $this->json($config->toArray());
	}

	#[Route('/{businessLocationId<\d+>}/slots/preview', name: 'api_admin_ecommerce_bopis_locations_slots_preview', methods: ['POST'])]
	public function previewSlots(int $businessLocationId, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$location = $this->locationRepository->find($businessLocationId);
		if (!$location instanceof BusinessLocation || (int) $location->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Business location not found.'], 404);
		}

		$config = $this->entityManager->getRepository(BopisLocationConfig::class)->findOneBy([
			'siteId' => $siteId,
			'businessLocationId' => $businessLocationId,
		]) ?? new BopisLocationConfig($siteId, $businessLocationId);

		$data = json_decode($request->getContent(), true);
		$data = is_array($data) ? $data : [];
		$schedule = $this->scheduleResolver->resolveForLocation($siteId, $config, $location);
		if (isset($data['pickupHoursOverride']) && is_array($data['pickupHoursOverride'])) {
			$schedule = StoreScheduleDefinition::fromArray($data['pickupHoursOverride'], $schedule->timezone);
			$errors = $this->scheduleValidator->validate($schedule);
			if ([] !== $errors) {
				return $this->json(['error' => 'Invalid pickup hours override.', 'details' => $errors], 422);
			}
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone($schedule->timezone));
		$days = isset($data['days']) && is_int($data['days']) ? max(1, min(30, $data['days'])) : 3;
		$slotDuration = isset($data['pickupSlotDurationMinutes']) && is_int($data['pickupSlotDurationMinutes']) ?
			max(15, min(240, $data['pickupSlotDurationMinutes'])) :
			$config->getPickupSlotDurationMinutes();
		$earliest = $now->modify(sprintf('+%d minutes', $config->getPrepLeadTimeMinutes()));
		$until = $now->modify(sprintf('+%d days', $days));
		$slots = $this->hoursEvaluator->generateSlots($schedule, $earliest, $until, $slotDuration);

		return $this->json([
			'timezone' => $schedule->timezone,
			'slots' => array_map(static fn ($w): array => $w->toArray(), array_slice($slots, 0, 200)),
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
