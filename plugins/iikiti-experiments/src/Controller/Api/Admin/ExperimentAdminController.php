<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Experiments\Audit\ExperimentsAuditActionProvider;
use iikiti\Extension\Experiments\Entity\Experiment;
use iikiti\Extension\Experiments\Entity\ExperimentGoal;
use iikiti\Extension\Experiments\Entity\ExperimentVariant;
use iikiti\Extension\Experiments\ExperimentsBundle;
use iikiti\Extension\Experiments\Repository\ExperimentRepository;
use iikiti\Extension\Experiments\Service\EcommerceSegmentResolver;
use iikiti\Extension\Experiments\Service\ExperimentLifecycleService;
use iikiti\Extension\Experiments\Service\FrequentistStatisticsCalculator;
use iikiti\Extension\Experiments\Service\PromoteWinnerService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(ExperimentsBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/admin/experiments')]
final class ExperimentAdminController extends AbstractController
{
	private const int MAX_PAYLOAD_BYTES = 65536;
	private const int MAX_VARIANTS = 10;
	private const int MAX_GOALS = 20;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ExperimentRepository $repository,
		private readonly ExperimentLifecycleService $lifecycleService,
		private readonly PromoteWinnerService $promoteWinnerService,
		private readonly FrequentistStatisticsCalculator $statsCalculator,
		private readonly EcommerceSegmentResolver $ecommerceResolver,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'api_admin_experiments_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$siteId = (int) $site->getId();

		$experiments = $this->repository->listForSite(
			$siteId,
			$request->query->getString('status') ?: null,
			$request->query->getString('scope') ?: null,
			$request->query->getString('q') ?: null,
		);

		return $this->noStoreJson([
			'items' => array_map($this->serializeExperiment(...), $experiments),
		]);
	}

	#[Route('/segments-catalog', name: 'api_admin_experiments_segments_catalog', methods: ['GET'])]
	public function segmentsCatalog(): JsonResponse
	{
		$site = $this->requireSite();
		$siteId = (int) $site->getId();

		/** @var list<UserGroup> $groups */
		$groups = $this->entityManager->getRepository(UserGroup::class)->findBy(['siteId' => $siteId]);
		$groupItems = [];
		foreach ($groups as $g) {
			if (null !== $g->getId()) {
				$groupItems[] = ['id' => (int) $g->getId(), 'name' => (string) ($g->getProperties()->get('name')?->getValue() ?? 'Group #'.$g->getId())];
			}
		}

		$ecommerceFields = [];
		if ($this->ecommerceResolver->isCheckoutActive($site)) {
			$ecommerceFields[] = ['key' => 'ecommerce.has_placed_order', 'label' => 'Has Placed Order', 'type' => 'boolean'];
			$ecommerceFields[] = ['key' => 'ecommerce.order_count', 'label' => 'Order Count', 'type' => 'number'];
			$ecommerceFields[] = ['key' => 'ecommerce.lifetime_spend_minor', 'label' => 'Lifetime Spend (minor units)', 'type' => 'number'];
			$ecommerceFields[] = ['key' => 'ecommerce.has_active_cart', 'label' => 'Has Active Cart', 'type' => 'boolean'];
		}
		if ($this->ecommerceResolver->isSubscriptionsActive($site)) {
			$ecommerceFields[] = ['key' => 'ecommerce.has_active_subscription', 'label' => 'Has Active Subscription', 'type' => 'boolean'];
		}

		return $this->noStoreJson([
			'userGroups' => $groupItems,
			'utmFields' => ['utm.utm_source', 'utm.utm_medium', 'utm.utm_campaign', 'utm.utm_term', 'utm.utm_content', 'utm.source'],
			'localeFields' => ['locale.tag', 'locale.language', 'locale.region'],
			'geoFields' => ['geo.country', 'geo.region', 'geo.continent', 'geo.is_eu'],
			'ecommerceFields' => $ecommerceFields,
		]);
	}

	#[Route('', name: 'api_admin_experiments_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$siteId = (int) $site->getId();
		$data = $this->decodeJson($request);
		if (null === $data) {
			return $this->noStoreJson(['error' => 'Invalid or oversized JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$slug = trim((string) ($data['slug'] ?? ''));
		$name = trim((string) ($data['name'] ?? ''));
		if ('' === $slug || 1 !== preg_match('/^[a-z0-9][a-z0-9_-]{1,127}$/D', $slug) || '' === $name) {
			return $this->noStoreJson(['error' => 'Valid slug and name are required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		if (null !== $this->repository->findBySlugForSite($siteId, $slug)) {
			return $this->noStoreJson(['error' => sprintf('Experiment slug "%s" already exists.', $slug)], Response::HTTP_CONFLICT);
		}

		$kind = in_array($data['kind'] ?? null, Experiment::VALID_KINDS, true) ? (string) $data['kind'] : Experiment::KIND_AB_TEST;
		$scope = in_array($data['scope'] ?? null, Experiment::VALID_SCOPES, true) ? (string) $data['scope'] : Experiment::SCOPE_BLOCK;

		$experiment = new Experiment($siteId, $slug, $name, $kind, $scope);
		$user = $this->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			$experiment->setCreatedById((int) $user->getId());
		}

		if ($error = $this->applyEditableFields($experiment, $data, $siteId)) {
			return $error;
		}
		$this->entityManager->persist($experiment);
		$this->entityManager->flush();
		$this->lifecycleService->invalidateCaches($experiment);

		$this->auditRecorder->record(
			summary: sprintf('Created experiment "%s"', $experiment->getSlug()),
			action: ExperimentsAuditActionProvider::ACTION_CREATED,
			objectType: 'experiments',
			objectId: $experiment->getId(),
			details: ['slug' => $experiment->getSlug(), 'kind' => $kind, 'scope' => $scope],
			siteId: $siteId,
		);

		return $this->noStoreJson($this->serializeExperiment($experiment), Response::HTTP_CREATED);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_experiments_get', methods: ['GET'])]
	public function getOne(int $id): JsonResponse
	{
		$site = $this->requireSite();
		$experiment = $this->repository->findForSite((int) $site->getId(), $id);
		if (null === $experiment) {
			return $this->noStoreJson(['error' => 'Experiment not found.'], Response::HTTP_NOT_FOUND);
		}

		return $this->noStoreJson($this->serializeExperiment($experiment));
	}

	#[Route('/{id<\d+>}', name: 'api_admin_experiments_update', methods: ['PUT'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$siteId = (int) $site->getId();
		$experiment = $this->repository->findForSite($siteId, $id);
		if (null === $experiment) {
			return $this->noStoreJson(['error' => 'Experiment not found.'], Response::HTTP_NOT_FOUND);
		}
		if (Experiment::STATUS_RUNNING === $experiment->getStatus()) {
			return $this->noStoreJson(['error' => 'Pause the experiment before editing variants or weights.'], Response::HTTP_CONFLICT);
		}

		$data = $this->decodeJson($request);
		if (null === $data) {
			return $this->noStoreJson(['error' => 'Invalid or oversized JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		if ($error = $this->applyEditableFields($experiment, $data, $siteId)) {
			return $error;
		}
		$this->entityManager->flush();
		$this->lifecycleService->invalidateCaches($experiment);

		$this->auditRecorder->record(
			summary: sprintf('Updated experiment "%s"', $experiment->getSlug()),
			action: ExperimentsAuditActionProvider::ACTION_UPDATED,
			objectType: 'experiments',
			objectId: $experiment->getId(),
			details: ['slug' => $experiment->getSlug()],
			siteId: $siteId,
		);

		return $this->noStoreJson($this->serializeExperiment($experiment));
	}

	#[Route('/{id<\d+>}', name: 'api_admin_experiments_delete', methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$site = $this->requireSite();
		$siteId = (int) $site->getId();
		$experiment = $this->repository->findForSite($siteId, $id);
		if (null === $experiment) {
			return $this->noStoreJson(['error' => 'Experiment not found.'], Response::HTTP_NOT_FOUND);
		}
		if (!in_array($experiment->getStatus(), [Experiment::STATUS_DRAFT, Experiment::STATUS_ARCHIVED], true)) {
			return $this->noStoreJson(['error' => 'Only draft or archived experiments can be deleted.'], Response::HTTP_CONFLICT);
		}

		$slug = $experiment->getSlug();
		$this->entityManager->remove($experiment);
		$this->entityManager->flush();
		$this->repository->invalidateSiteCache($siteId);

		$this->auditRecorder->record(
			summary: sprintf('Deleted experiment "%s"', $slug),
			action: ExperimentsAuditActionProvider::ACTION_DELETED,
			objectType: 'experiments',
			objectId: $id,
			details: ['slug' => $slug],
			siteId: $siteId,
		);

		return $this->noStoreJson(['deleted' => true]);
	}

	#[Route('/{id<\d+>}/transition', name: 'api_admin_experiments_transition', methods: ['POST'])]
	public function transition(int $id, Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$experiment = $this->repository->findForSite((int) $site->getId(), $id);
		if (null === $experiment) {
			return $this->noStoreJson(['error' => 'Experiment not found.'], Response::HTTP_NOT_FOUND);
		}
		$data = $this->decodeJson($request);
		$targetStatus = is_string($data['status'] ?? null) ? $data['status'] : '';

		try {
			$this->lifecycleService->transition($experiment, $targetStatus);
		} catch (\DomainException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->noStoreJson($this->serializeExperiment($experiment));
	}

	#[Route('/{id<\d+>}/promote-winner', name: 'api_admin_experiments_promote_winner', methods: ['POST'])]
	public function promoteWinner(int $id, Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$experiment = $this->repository->findForSite((int) $site->getId(), $id);
		if (null === $experiment) {
			return $this->noStoreJson(['error' => 'Experiment not found.'], Response::HTTP_NOT_FOUND);
		}
		$data = $this->decodeJson($request);
		$variantKey = is_string($data['variantKey'] ?? null) ? $data['variantKey'] : '';
		$winner = $experiment->findVariantByKey($variantKey);
		if (null === $winner) {
			return $this->noStoreJson(['error' => 'Variant not found.'], Response::HTTP_NOT_FOUND);
		}

		$this->promoteWinnerService->promote($experiment, $winner);

		return $this->noStoreJson($this->serializeExperiment($experiment));
	}

	#[Route('/{id<\d+>}/report', name: 'api_admin_experiments_report', methods: ['GET'])]
	public function report(int $id, Request $request): JsonResponse
	{
		$site = $this->requireSite();
		$siteId = (int) $site->getId();
		$experiment = $this->repository->findForSite($siteId, $id);
		if (null === $experiment) {
			return $this->noStoreJson(['error' => 'Experiment not found.'], Response::HTTP_NOT_FOUND);
		}

		$requestedGoalKey = $request->query->getString('goalKey');
		$selectedGoal = null;
		foreach ($experiment->getGoals() as $g) {
			if ('' !== $requestedGoalKey && $g->getGoalKey() === $requestedGoalKey) {
				$selectedGoal = $g;
				break;
			}
			if (null === $selectedGoal && $g->isPrimary()) {
				$selectedGoal = $g;
			}
		}
		if (null === $selectedGoal && $experiment->getGoals()->count() > 0) {
			$selectedGoal = $experiment->getGoals()->first() ?: null;
		}
		$selectedGoalId = $selectedGoal?->getId();

		$rows = $this->repository->fetchRollupsForExperiment($siteId, $id);
		$exposuresByVariant = [];
		$conversionsByVariantAndGoal = [];
		$consentBreakdown = ['cookieless' => ['exposures' => 0, 'conversions' => 0], 'consented' => ['exposures' => 0, 'conversions' => 0]];

		foreach ($rows as $row) {
			$vId = (int) $row['variant_id'];
			$gId = null !== $row['goal_id'] ? (int) $row['goal_id'] : null;
			$cState = 'consented' === $row['consent_state'] ? 'consented' : 'cookieless';
			if (null === $gId) {
				$expCount = (int) $row['unique_exposures'];
				$exposuresByVariant[$vId] = ($exposuresByVariant[$vId] ?? 0) + $expCount;
				$consentBreakdown[$cState]['exposures'] += $expCount;
			} else {
				$convCount = (int) $row['unique_conversions'];
				$conversionsByVariantAndGoal[$vId][$gId] = ($conversionsByVariantAndGoal[$vId][$gId] ?? 0) + $convCount;
				if (null === $selectedGoalId || $gId === $selectedGoalId) {
					$consentBreakdown[$cState]['conversions'] += $convCount;
				}
			}
		}

		$control = $experiment->getControlVariant();
		$controlId = $control?->getId() ?? 0;
		$controlMetrics = [
			'exposures' => $exposuresByVariant[$controlId] ?? 0,
			'conversions' => null !== $selectedGoalId ? ($conversionsByVariantAndGoal[$controlId][$selectedGoalId] ?? 0) : 0,
		];

		$variantReports = [];
		$srmInput = [];
		foreach ($experiment->getVariants() as $variant) {
			$vId = $variant->getId() ?? 0;
			$vExposures = $exposuresByVariant[$vId] ?? 0;
			$vConversions = null !== $selectedGoalId ? ($conversionsByVariantAndGoal[$vId][$selectedGoalId] ?? 0) : 0;
			$srmInput[] = ['exposures' => $vExposures, 'weightBps' => $variant->getWeightBps()];

			$stats = $this->statsCalculator->compareVariant(
				$controlMetrics,
				['exposures' => $vExposures, 'conversions' => $vConversions],
				$experiment->getMinSampleSize(),
				$experiment->getConfidenceLevel(),
			);

			$perGoal = [];
			foreach ($experiment->getGoals() as $g) {
				$gId = $g->getId();
				if (null !== $gId) {
					$perGoal[$g->getGoalKey()] = $conversionsByVariantAndGoal[$vId][$gId] ?? 0;
				}
			}

			$variantReports[] = [
				'id' => $vId,
				'variantKey' => $variant->getVariantKey(),
				'label' => $variant->getLabel(),
				'isControl' => $variant->isControl(),
				'weightBps' => $variant->getWeightBps(),
				'exposures' => $vExposures,
				'conversions' => $vConversions,
				'goalConversions' => $perGoal,
				'stats' => $stats,
			];
		}

		return $this->noStoreJson([
			'experiment' => $this->serializeExperiment($experiment),
			'selectedGoalKey' => $selectedGoal?->getGoalKey(),
			'variants' => $variantReports,
			'srm' => $this->statsCalculator->checkSampleRatioMismatch($srmInput),
			'consentBreakdown' => $consentBreakdown,
			'dailyRollups' => $rows,
		]);
	}

	/** @param array<string, mixed> $data */
	private function applyEditableFields(Experiment $experiment, array $data, int $siteId): ?JsonResponse
	{
		if (is_string($data['name'] ?? null) && '' !== trim($data['name'])) {
			$experiment->setName(trim($data['name']));
		}
		if (array_key_exists('description', $data)) {
			$experiment->setDescription(is_string($data['description']) ? $data['description'] : null);
		}
		if (array_key_exists('targetObjectId', $data)) {
			$targetId = is_numeric($data['targetObjectId']) ? (int) $data['targetObjectId'] : null;
			if (null !== $targetId && $targetId > 0) {
				$obj = $this->entityManager->find(DbObject::class, $targetId);
				if (!$obj instanceof DbObject || (int) $obj->getSiteId() !== $siteId) {
					return $this->noStoreJson(['error' => 'targetObjectId does not belong to the active site.'], Response::HTTP_UNPROCESSABLE_ENTITY);
				}
			}
			$experiment->setTargetObjectId($targetId);
		}
		if (array_key_exists('targetBlockId', $data)) {
			$experiment->setTargetBlockId(is_string($data['targetBlockId']) ? $data['targetBlockId'] : null);
		}
		if (array_key_exists('exclusionGroup', $data)) {
			$experiment->setExclusionGroup(is_string($data['exclusionGroup']) && '' !== trim($data['exclusionGroup']) ? trim($data['exclusionGroup']) : null);
		}
		if (is_string($data['deliveryMode'] ?? null) && in_array($data['deliveryMode'], [Experiment::DELIVERY_SWAP, Experiment::DELIVERY_REDIRECT], true)) {
			$experiment->setDeliveryMode($data['deliveryMode']);
		}
		if (is_numeric($data['trafficAllocationBps'] ?? null)) {
			$experiment->setTrafficAllocationBps((int) $data['trafficAllocationBps']);
		}
		if (is_numeric($data['minSampleSize'] ?? null)) {
			$experiment->setMinSampleSize((int) $data['minSampleSize']);
		}
		if (is_numeric($data['confidenceLevel'] ?? null)) {
			$experiment->setConfidenceLevel((int) $data['confidenceLevel']);
		}

		if (array_key_exists('startAt', $data)) {
			$startAt = $this->parseDateTime($data['startAt']);
			if (false === $startAt) {
				return $this->noStoreJson(['error' => 'Invalid startAt datetime.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$experiment->setStartAt($startAt);
		}
		if (array_key_exists('endAt', $data)) {
			$endAt = $this->parseDateTime($data['endAt']);
			if (false === $endAt) {
				return $this->noStoreJson(['error' => 'Invalid endAt datetime.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$experiment->setEndAt($endAt);
		}
		if (null !== $experiment->getStartAt() && null !== $experiment->getEndAt() && $experiment->getEndAt() <= $experiment->getStartAt()) {
			return $this->noStoreJson(['error' => 'endAt must be after startAt.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		if (is_array($data['variants'] ?? null)) {
			if (count($data['variants']) > self::MAX_VARIANTS) {
				return $this->noStoreJson(['error' => sprintf('Maximum %d variants allowed.', self::MAX_VARIANTS)], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$seenKeys = [];
			$incomingByKey = [];
			foreach ($data['variants'] as $idx => $vData) {
				if (!is_array($vData) || !is_string($vData['variantKey'] ?? null) || '' === trim($vData['variantKey'])) {
					return $this->noStoreJson(['error' => 'Every variant requires a non-empty variantKey.'], Response::HTTP_UNPROCESSABLE_ENTITY);
				}
				$key = trim($vData['variantKey']);
				if (isset($seenKeys[$key])) {
					return $this->noStoreJson(['error' => sprintf('Duplicate variantKey "%s".', $key)], Response::HTTP_UNPROCESSABLE_ENTITY);
				}
				$seenKeys[$key] = true;

				$payload = is_array($vData['payload'] ?? null) ? $vData['payload'] : [];
				if (is_numeric($payload['pageId'] ?? null) && (int) $payload['pageId'] > 0) {
					$page = $this->entityManager->find(Page::class, (int) $payload['pageId']);
					if (!$page instanceof Page || (int) $page->getSiteId() !== $siteId) {
						return $this->noStoreJson(['error' => sprintf('Variant "%s" references a pageId not owned by this site.', $key)], Response::HTTP_UNPROCESSABLE_ENTITY);
					}
				}
				$incomingByKey[$key] = ['idx' => (int) $idx, 'data' => $vData, 'payload' => $payload];
			}

			// Reconcile existing variants in place (prevents unique-constraint 500 and cascading rollup loss).
			$existingByKey = [];
			foreach ($experiment->getVariants() as $existing) {
				$existingByKey[$existing->getVariantKey()] = $existing;
			}
			foreach ($existingByKey as $key => $existing) {
				if (!isset($incomingByKey[$key])) {
					$vId = $existing->getId();
					if (null !== $vId && ($experiment->getWinnerVariantId() === $vId || $this->repository->variantHasRollups($siteId, $vId))) {
						return $this->noStoreJson(['error' => sprintf('Cannot remove variant "%s" because it has recorded rollups or is the promoted winner.', $key)], Response::HTTP_CONFLICT);
					}
					$experiment->getVariants()->removeElement($existing);
				}
			}
			foreach ($incomingByKey as $key => $entry) {
				$vData = $entry['data'];
				$label = is_string($vData['label'] ?? null) && '' !== trim($vData['label']) ? trim($vData['label']) : $key;
				$isControl = (bool) ($vData['isControl'] ?? false);
				$weightBps = is_numeric($vData['weightBps'] ?? null) ? (int) $vData['weightBps'] : 5000;
				$priority = is_numeric($vData['priority'] ?? null) ? (int) $vData['priority'] : $entry['idx'];
				$rules = is_array($vData['rules'] ?? null) ? $vData['rules'] : [];

				if (isset($existingByKey[$key])) {
					$variant = $existingByKey[$key];
					$variant->setLabel($label);
					$variant->setIsControl($isControl);
					$variant->setWeightBps($weightBps);
					$variant->setPriority($priority);
					$variant->setRulesJson($rules);
					$variant->setPayloadJson($entry['payload']);
				} else {
					$variant = new ExperimentVariant($experiment, $key, $label, $isControl, $weightBps, $priority);
					$variant->setRulesJson($rules);
					$variant->setPayloadJson($entry['payload']);
					$experiment->addVariant($variant);
				}
			}
		}

		if (is_array($data['goals'] ?? null)) {
			if (count($data['goals']) > self::MAX_GOALS) {
				return $this->noStoreJson(['error' => sprintf('Maximum %d goals allowed.', self::MAX_GOALS)], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$seenGoalKeys = [];
			$incomingGoals = [];
			foreach ($data['goals'] as $gData) {
				if (!is_array($gData) || !is_string($gData['goalKey'] ?? null) || '' === trim($gData['goalKey']) || !in_array($gData['goalType'] ?? null, ExperimentGoal::VALID_TYPES, true)) {
					return $this->noStoreJson(['error' => 'Every goal requires a non-empty goalKey and valid goalType.'], Response::HTTP_UNPROCESSABLE_ENTITY);
				}
				$gKey = trim($gData['goalKey']);
				if (isset($seenGoalKeys[$gKey])) {
					return $this->noStoreJson(['error' => sprintf('Duplicate goalKey "%s".', $gKey)], Response::HTTP_UNPROCESSABLE_ENTITY);
				}
				$seenGoalKeys[$gKey] = true;
				$incomingGoals[$gKey] = $gData;
			}

			$existingGoals = [];
			foreach ($experiment->getGoals() as $existing) {
				$existingGoals[$existing->getGoalKey()] = $existing;
			}
			foreach ($existingGoals as $gKey => $existing) {
				if (!isset($incomingGoals[$gKey])) {
					$experiment->getGoals()->removeElement($existing);
				}
			}
			foreach ($incomingGoals as $gKey => $gData) {
				$label = is_string($gData['label'] ?? null) && '' !== trim($gData['label']) ? trim($gData['label']) : $gKey;
				$goalType = (string) $gData['goalType'];
				$isPrimary = (bool) ($gData['isPrimary'] ?? false);
				$cfg = is_array($gData['config'] ?? null) ? $gData['config'] : [];

				if (isset($existingGoals[$gKey])) {
					$goal = $existingGoals[$gKey];
					$goal->setLabel($label);
					$goal->setGoalType($goalType);
					$goal->setIsPrimary($isPrimary);
					$goal->setConfigJson($cfg);
				} else {
					$experiment->addGoal(new ExperimentGoal($experiment, $gKey, $label, $goalType, $isPrimary, $cfg));
				}
			}
		}

		return null;
	}

	private function parseDateTime(mixed $value): \DateTimeImmutable|false|null
	{
		if (null === $value || '' === $value) {
			return null;
		}
		if (!is_string($value)) {
			return false;
		}
		try {
			return new \DateTimeImmutable($value);
		} catch (\Throwable) {
			return false;
		}
	}

	/** @return array<string, mixed> */
	private function serializeExperiment(Experiment $experiment): array
	{
		$variants = [];
		foreach ($experiment->getVariants() as $v) {
			$variants[] = [
				'id' => $v->getId(),
				'variantKey' => $v->getVariantKey(),
				'label' => $v->getLabel(),
				'isControl' => $v->isControl(),
				'weightBps' => $v->getWeightBps(),
				'priority' => $v->getPriority(),
				'rules' => $v->getRulesJson(),
				'payload' => $v->getPayloadJson(),
			];
		}

		$goals = [];
		foreach ($experiment->getGoals() as $g) {
			$goals[] = [
				'id' => $g->getId(),
				'goalKey' => $g->getGoalKey(),
				'label' => $g->getLabel(),
				'goalType' => $g->getGoalType(),
				'isPrimary' => $g->isPrimary(),
				'config' => $g->getConfigJson(),
			];
		}

		return [
			'id' => $experiment->getId(),
			'siteId' => $experiment->getSiteId(),
			'slug' => $experiment->getSlug(),
			'name' => $experiment->getName(),
			'description' => $experiment->getDescription(),
			'kind' => $experiment->getKind(),
			'scope' => $experiment->getScope(),
			'status' => $experiment->getStatus(),
			'targetObjectId' => $experiment->getTargetObjectId(),
			'targetBlockId' => $experiment->getTargetBlockId(),
			'exclusionGroup' => $experiment->getExclusionGroup(),
			'deliveryMode' => $experiment->getDeliveryMode(),
			'trafficAllocationBps' => $experiment->getTrafficAllocationBps(),
			'minSampleSize' => $experiment->getMinSampleSize(),
			'confidenceLevel' => $experiment->getConfidenceLevel(),
			'winnerVariantId' => $experiment->getWinnerVariantId(),
			'startAt' => $experiment->getStartAt()?->format(\DateTimeInterface::ATOM),
			'endAt' => $experiment->getEndAt()?->format(\DateTimeInterface::ATOM),
			'createdAt' => $experiment->getCreatedAt()->format(\DateTimeInterface::ATOM),
			'updatedAt' => $experiment->getUpdatedAt()->format(\DateTimeInterface::ATOM),
			'variants' => $variants,
			'goals' => $goals,
		];
	}

	private function requireSite(): Site
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			throw $this->createNotFoundException('Active site context is required.');
		}

		return $site;
	}

	/** @return array<string, mixed>|null */
	private function decodeJson(Request $request): ?array
	{
		$raw = $request->getContent();
		if (strlen($raw) > self::MAX_PAYLOAD_BYTES) {
			return null;
		}
		$decoded = json_decode($raw, true);

		return is_array($decoded) ? $decoded : null;
	}

	/** @param array<string, mixed> $data */
	private function noStoreJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
	}
}
