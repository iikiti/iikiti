<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\PopupsAndBanners\Audit\PopupsAuditActionProvider;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use iikiti\Extension\PopupsAndBanners\Pipeline\PopupPipelineSyncService;
use iikiti\Extension\PopupsAndBanners\PopupsAndBannersBundle;
use iikiti\Extension\PopupsAndBanners\Repository\PopupCampaignRepository;
use iikiti\Extension\PopupsAndBanners\Repository\PopupDailyRollupRepository;
use iikiti\Extension\PopupsAndBanners\Service\PopupExperimentBridge;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/popups')]
final class PopupCampaignAdminController extends AbstractController
{
	private const int MAX_JSON_CONFIG_BYTES = 16384;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PopupCampaignRepository $repository,
		private readonly PopupDailyRollupRepository $rollupRepository,
		private readonly PopupPipelineSyncService $pipelineSyncService,
		private readonly PopupExperimentBridge $experimentBridge,
		private readonly DatabaseCacheManager $cacheManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[Route('', name: 'api_admin_popups_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		[$site, $error] = $this->authorizeSite();
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$siteId = (int) $site->getId();
		$type = $request->query->get('type');
		$purpose = $request->query->get('purpose');
		$campaigns = $this->repository->findAllForSite(
			$siteId,
			is_string($type) ? $type : null,
			is_string($purpose) ? $purpose : null,
		);

		$ids = array_values(array_filter(array_map(static fn (PopupCampaign $c): int => (int) ($c->getId() ?? 0), $campaigns), static fn (int $id): bool => $id > 0));
		$rollups = $this->rollupRepository->summarizeByCampaign($siteId, $ids, 30);
		$linkedPipelines = $this->pipelineSyncService->describeLinkedPipelines($siteId, $campaigns);

		return $this->privateJson([
			'items' => array_map(
				fn (PopupCampaign $c): array => $this->serializeCampaign(
					$c,
					$rollups[(int) ($c->getId() ?? 0)] ?? null,
					null !== $c->getPipelineSlug() ? ($linkedPipelines[$c->getPipelineSlug()] ?? null) : null,
					true,
				),
				$campaigns,
			),
			'experimentsAvailable' => $this->experimentBridge->isAvailableForSite($site),
			'availableExperiments' => $this->experimentBridge->listPopupExperiments($site),
		]);
	}

	#[Route('', name: 'api_admin_popups_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		[$site, $error, $user] = $this->authorizeSite();
		if (null !== $error || !$site instanceof Site || !$user instanceof User) {
			return $error ?? $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = (int) $site->getId();
		$slug = $this->sanitizeSlug(is_string($payload['slug'] ?? null) ? $payload['slug'] : '');
		if ('' === $slug) {
			return $this->privateJson(['error' => 'A valid slug (a-z, 0-9, -, _) is required.'], Response::HTTP_BAD_REQUEST);
		}

		$campaign = new PopupCampaign();
		$campaign->setSiteId($siteId);
		$campaign->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		if (null !== $user->getId()) {
			$campaign->setCreatorId($user->getId());
		}
		$campaign->setSlug($slug);
		$campaign->setIsPublished(false);

		$validationError = $this->applyPayload($campaign, $payload, $site);
		if (null !== $validationError) {
			return $this->privateJson(['error' => $validationError], Response::HTTP_BAD_REQUEST);
		}

		$this->entityManager->persist($campaign);
		$this->entityManager->flush();

		$campaignId = (int) $campaign->getId();
		if (!$this->repository->claimSlug($siteId, $campaignId, $slug)) {
			$this->entityManager->remove($campaign);
			$this->entityManager->flush();

			return $this->privateJson(['error' => sprintf('Slug "%s" is already in use on this site.', $slug)], Response::HTTP_CONFLICT);
		}

		$this->cacheManager->invalidate(PopupCampaign::class);
		$titleForAudit = '' !== $campaign->getTitle() ? $campaign->getTitle() : $slug;
		$this->auditRecorder->record(
			action: PopupsAuditActionProvider::ACTION_CREATED,
			objectType: 'PopupCampaign',
			objectId: (string) $campaignId,
			summary: sprintf('Created popup campaign "%s" (%s).', $titleForAudit, $campaign->getPopupType()),
			siteId: $siteId,
		);

		$syncResult = null;
		if (($payload['syncPipeline'] ?? true) === true) {
			$syncResult = $this->pipelineSyncService->syncQuickTrigger($campaign, null !== $user->getId() ? (int) $user->getId() : null);
		}

		return $this->privateJson([
			'item' => $this->serializeCampaign($campaign),
			'pipelineSync' => $syncResult,
		], Response::HTTP_CREATED);
	}

	#[Route('/{id}', name: 'api_admin_popups_get', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function get(int $id): JsonResponse
	{
		[$site, $error] = $this->authorizeSite();
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$siteId = (int) $site->getId();
		$campaign = $this->loadSiteCampaign($siteId, $id);
		if (!$campaign instanceof PopupCampaign) {
			return $this->privateJson(['error' => 'Popup campaign not found.'], Response::HTTP_NOT_FOUND);
		}

		$series = $this->rollupRepository->fetchSeries($siteId, $id, 30);

		return $this->privateJson([
			'item' => $this->serializeCampaign($campaign),
			'series' => $series,
			'experimentsAvailable' => $this->experimentBridge->isAvailableForSite($site),
			'availableExperiments' => $this->experimentBridge->listPopupExperiments($site),
		]);
	}

	#[Route('/{id}', name: 'api_admin_popups_update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		[$site, $error, $user] = $this->authorizeSite();
		if (null !== $error || !$site instanceof Site || !$user instanceof User) {
			return $error ?? $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$siteId = (int) $site->getId();
		$campaign = $this->loadSiteCampaign($siteId, $id);
		if (!$campaign instanceof PopupCampaign) {
			return $this->privateJson(['error' => 'Popup campaign not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$slugChanged = false;
		if (array_key_exists('slug', $payload) && is_string($payload['slug'])) {
			$newSlug = $this->sanitizeSlug($payload['slug']);
			if ('' === $newSlug) {
				return $this->privateJson(['error' => 'Invalid slug format.'], Response::HTTP_BAD_REQUEST);
			}
			if ($newSlug !== $campaign->getSlug()) {
				if (!$this->repository->claimSlug($siteId, $id, $newSlug)) {
					return $this->privateJson(['error' => sprintf('Slug "%s" is already in use on this site.', $newSlug)], Response::HTTP_CONFLICT);
				}
				$campaign->setSlug($newSlug);
				$slugChanged = true;
			}
		}

		$validationError = $this->applyPayload($campaign, $payload, $site);
		if (null !== $validationError) {
			return $this->privateJson(['error' => $validationError], Response::HTTP_BAD_REQUEST);
		}

		$this->entityManager->flush();
		$this->cacheManager->invalidate(PopupCampaign::class);

		$updateTitle = '' !== $campaign->getTitle() ? $campaign->getTitle() : $campaign->getSlug();
		$this->auditRecorder->record(
			action: PopupsAuditActionProvider::ACTION_UPDATED,
			objectType: 'PopupCampaign',
			objectId: (string) $id,
			summary: sprintf('Updated popup campaign "%s".', $updateTitle),
			siteId: $siteId,
		);

		$syncResult = null;
		$shouldSync = ($payload['syncPipeline'] ?? false) === true || ($slugChanged && null !== $campaign->getPipelineSlug());
		if ($shouldSync) {
			$syncResult = $this->pipelineSyncService->syncQuickTrigger(
				$campaign,
				null !== $user->getId() ? (int) $user->getId() : null,
				($payload['forceOverwritePipeline'] ?? false) === true,
			);
		}

		return $this->privateJson([
			'item' => $this->serializeCampaign($campaign),
			'pipelineSync' => $syncResult,
		]);
	}

	#[Route('/{id}/publish', name: 'api_admin_popups_publish', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function publish(int $id): JsonResponse
	{
		return $this->togglePublished($id, true);
	}

	#[Route('/{id}/unpublish', name: 'api_admin_popups_unpublish', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function unpublish(int $id): JsonResponse
	{
		return $this->togglePublished($id, false);
	}

	#[Route('/{id}/duplicate', name: 'api_admin_popups_duplicate', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function duplicate(int $id): JsonResponse
	{
		[$site, $error, $user] = $this->authorizeSite();
		if (null !== $error || !$site instanceof Site || !$user instanceof User) {
			return $error ?? $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$siteId = (int) $site->getId();
		$source = $this->loadSiteCampaign($siteId, $id);
		if (!$source instanceof PopupCampaign) {
			return $this->privateJson(['error' => 'Popup campaign not found.'], Response::HTTP_NOT_FOUND);
		}

		$copySlug = substr($source->getSlug(), 0, 110).'-copy-'.substr(bin2hex(random_bytes(3)), 0, 6);
		$copy = new PopupCampaign();
		$copy->setSiteId($siteId);
		$copy->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		if (null !== $user->getId()) {
			$copy->setCreatorId($user->getId());
		}
		$copy->setSlug($copySlug);
		$copy->setPopupType($source->getPopupType());
		$copy->setPlacement($source->getPlacement());
		$copy->setPurpose($source->getPurpose());
		$copy->setPriority($source->getPriority());
		$triggerCopy = $source->getTriggerConfig();
		unset($triggerCopy['syncedGraphHash'], $triggerCopy['pipelineManaged']);
		$copy->setTriggerConfig($triggerCopy);
		$copy->setTargetingRules($source->getTargetingRules());
		$copy->setFrequencyCap($source->getFrequencyCap());
		$copy->setDisplayOptions($source->getDisplayOptions());
		$copy->setProperty('title', trim($source->getTitle().' (Copy)'));
		$copy->setProperty('blocks', $source->getBlocks());
		$copy->setProperty('blocks_draft', $source->getBlocksDraft() ?? $source->getBlocks());
		$copy->setProperty('draft_version', 1);
		$copy->setIsPublished(false);

		$this->entityManager->persist($copy);
		$this->entityManager->flush();

		$copyId = (int) $copy->getId();
		if (!$this->repository->claimSlug($siteId, $copyId, $copySlug)) {
			$this->entityManager->remove($copy);
			$this->entityManager->flush();

			return $this->privateJson(['error' => 'Could not allocate unique slug for duplicated campaign.'], Response::HTTP_CONFLICT);
		}

		$this->cacheManager->invalidate(PopupCampaign::class);

		$this->auditRecorder->record(
			action: PopupsAuditActionProvider::ACTION_CREATED,
			objectType: 'PopupCampaign',
			objectId: (string) $copyId,
			summary: sprintf('Duplicated popup campaign #%d as "%s".', $id, $copySlug),
			siteId: $siteId,
		);

		return $this->privateJson(['item' => $this->serializeCampaign($copy)], Response::HTTP_CREATED);
	}

	#[Route('/{id}/sync-pipeline', name: 'api_admin_popups_sync_pipeline', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function syncPipeline(int $id, Request $request): JsonResponse
	{
		[$site, $error, $user] = $this->authorizeSite();
		if (null !== $error || !$site instanceof Site || !$user instanceof User) {
			return $error ?? $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$campaign = $this->loadSiteCampaign((int) $site->getId(), $id);
		if (!$campaign instanceof PopupCampaign) {
			return $this->privateJson(['error' => 'Popup campaign not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->decodeJson($request) ?? [];
		$result = $this->pipelineSyncService->syncQuickTrigger(
			$campaign,
			null !== $user->getId() ? (int) $user->getId() : null,
			($payload['forceOverwrite'] ?? false) === true,
		);

		$status = $result['divergenceDetected'] ? Response::HTTP_CONFLICT : ($result['synced'] ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);

		return $this->privateJson($result, $status);
	}

	#[Route('/{id}', name: 'api_admin_popups_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		[$site, $error] = $this->authorizeSite();
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$siteId = (int) $site->getId();
		$campaign = $this->loadSiteCampaign($siteId, $id);
		if (!$campaign instanceof PopupCampaign) {
			return $this->privateJson(['error' => 'Popup campaign not found.'], Response::HTTP_NOT_FOUND);
		}

		$slug = $campaign->getSlug();
		$this->pipelineSyncService->disableOrDetachPipeline($campaign);
		$this->repository->releaseSlug($id);
		$this->entityManager->remove($campaign);
		$this->entityManager->flush();
		$this->cacheManager->invalidate(PopupCampaign::class);

		$this->auditRecorder->record(
			action: PopupsAuditActionProvider::ACTION_DELETED,
			objectType: 'PopupCampaign',
			objectId: (string) $id,
			summary: sprintf('Deleted popup campaign "%s".', $slug),
			siteId: $siteId,
		);

		$response = new JsonResponse(null, Response::HTTP_NO_CONTENT);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function togglePublished(int $id, bool $publish): JsonResponse
	{
		[$site, $error] = $this->authorizeSite();
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$siteId = (int) $site->getId();
		$campaign = $this->loadSiteCampaign($siteId, $id);
		if (!$campaign instanceof PopupCampaign) {
			return $this->privateJson(['error' => 'Popup campaign not found.'], Response::HTTP_NOT_FOUND);
		}

		if ($publish) {
			$draft = $campaign->getBlocksDraft();
			if (null !== $draft) {
				$campaign->setProperty('blocks', $draft);
				$campaign->setProperty('draft_version', $campaign->getDraftVersion() + 1);
			}
		}

		$campaign->setIsPublished($publish);
		$this->entityManager->flush();
		$this->pipelineSyncService->syncEnabledState($campaign, $publish);
		$this->cacheManager->invalidate(PopupCampaign::class);

		$toggleTitle = '' !== $campaign->getTitle() ? $campaign->getTitle() : $campaign->getSlug();
		$this->auditRecorder->record(
			action: $publish ? PopupsAuditActionProvider::ACTION_PUBLISHED : PopupsAuditActionProvider::ACTION_UNPUBLISHED,
			objectType: 'PopupCampaign',
			objectId: (string) $id,
			summary: sprintf('%s popup campaign "%s".', $publish ? 'Published' : 'Unpublished', $toggleTitle),
			siteId: $siteId,
		);

		return $this->privateJson(['item' => $this->serializeCampaign($campaign)]);
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return string|null Error message if validation fails
	 */
	private function applyPayload(PopupCampaign $campaign, array $payload, Site $site): ?string
	{
		if (isset($payload['title']) && is_string($payload['title'])) {
			$campaign->setProperty('title', substr(trim($payload['title']), 0, 255));
		}
		if (isset($payload['type']) && is_string($payload['type']) && in_array($payload['type'], PopupCampaign::VALID_TYPES, true)) {
			$campaign->setPopupType($payload['type']);
		}
		if (isset($payload['placement']) && is_string($payload['placement']) && in_array($payload['placement'], PopupCampaign::VALID_PLACEMENTS, true)) {
			$campaign->setPlacement($payload['placement']);
		}
		if (isset($payload['purpose']) && is_string($payload['purpose']) && in_array($payload['purpose'], PopupCampaign::VALID_PURPOSES, true)) {
			$campaign->setPurpose($payload['purpose']);
		}
		if (isset($payload['priority']) && is_numeric($payload['priority'])) {
			$campaign->setPriority((int) $payload['priority']);
		}

		foreach (['trigger', 'targeting', 'frequencyCap', 'display'] as $jsonField) {
			if (isset($payload[$jsonField]) && is_array($payload[$jsonField])) {
				$encoded = json_encode($payload[$jsonField]);
				if (false === $encoded || strlen($encoded) > self::MAX_JSON_CONFIG_BYTES) {
					return sprintf('Configuration field "%s" exceeds maximum size of %d bytes.', $jsonField, self::MAX_JSON_CONFIG_BYTES);
				}
			}
		}

		if (isset($payload['trigger']) && is_array($payload['trigger'])) {
			// Preserve server-managed divergence tracking keys across Quick Trigger saves.
			$existingTrigger = $campaign->getTriggerConfig();
			$incomingTrigger = $payload['trigger'];
			foreach (['syncedGraphHash', 'pipelineManaged'] as $internalKey) {
				if (array_key_exists($internalKey, $existingTrigger) && !array_key_exists($internalKey, $incomingTrigger)) {
					$incomingTrigger[$internalKey] = $existingTrigger[$internalKey];
				}
			}
			$campaign->setTriggerConfig($incomingTrigger);
		}
		if (isset($payload['targeting']) && is_array($payload['targeting'])) {
			$campaign->setTargetingRules($payload['targeting']);
		}
		if (isset($payload['frequencyCap']) && is_array($payload['frequencyCap'])) {
			$mergedCap = array_merge($campaign->getFrequencyCap(), $payload['frequencyCap']);
			$campaign->setFrequencyCap($mergedCap);
		}
		if (isset($payload['display']) && is_array($payload['display'])) {
			$mergedDisplay = array_merge($campaign->getDisplayOptions(), $payload['display']);
			$campaign->setDisplayOptions($mergedDisplay);
		}

		if (array_key_exists('experimentId', $payload)) {
			$expId = is_numeric($payload['experimentId']) ? (int) $payload['experimentId'] : null;
			if (null !== $expId && $expId > 0 && !$this->experimentBridge->hasExperimentForSite((int) $site->getId(), $expId)) {
				return 'Referenced experiment does not exist on this site.';
			}
			$campaign->setExperimentId($expId);
		}

		if (array_key_exists('startAt', $payload)) {
			[$parsedStart, $startErr] = $this->parseDateTime($payload['startAt'], 'startAt');
			if (null !== $startErr) {
				return $startErr;
			}
			$campaign->setStartAt($parsedStart);
		}
		if (array_key_exists('endAt', $payload)) {
			[$parsedEnd, $endErr] = $this->parseDateTime($payload['endAt'], 'endAt');
			if (null !== $endErr) {
				return $endErr;
			}
			$campaign->setEndAt($parsedEnd);
		}

		return null;
	}

	/**
	 * @param array{impressions: int, dismissals: int, clicks: int, conversions: int}|null          $metrics
	 * @param array{id: int, slug: string, name: string, executionMode: string, enabled: bool}|null $linkedPipeline
	 *
	 * @return array<string, mixed>
	 */
	private function serializeCampaign(PopupCampaign $campaign, ?array $metrics = null, ?array $linkedPipeline = null, bool $linkedPipelineLoaded = false): array
	{
		$id = (int) ($campaign->getId() ?? 0);
		$impressions = $metrics['impressions'] ?? 0;
		$conversions = $metrics['conversions'] ?? 0;
		$resolvedPipeline = $linkedPipelineLoaded ? $linkedPipeline : $this->pipelineSyncService->describeLinkedPipeline($campaign);

		return [
			'id' => $id,
			'siteId' => (int) $campaign->getSiteId(),
			'slug' => $campaign->getSlug(),
			'title' => $campaign->getTitle(),
			'type' => $campaign->getPopupType(),
			'placement' => $campaign->getPlacement(),
			'purpose' => $campaign->getPurpose(),
			'priority' => $campaign->getPriority(),
			'isPublished' => $campaign->isPublished(),
			'trigger' => $campaign->getTriggerConfig(),
			'targeting' => $campaign->getTargetingRules(),
			'frequencyCap' => $campaign->getFrequencyCap(),
			'display' => $campaign->getDisplayOptions(),
			'experimentId' => $campaign->getExperimentId(),
			'pipelineSlug' => $campaign->getPipelineSlug(),
			'linkedPipeline' => $resolvedPipeline,
			'startAt' => $campaign->getStartAt()?->format(\DateTimeInterface::ATOM),
			'endAt' => $campaign->getEndAt()?->format(\DateTimeInterface::ATOM),
			'editorUrl' => sprintf('/_editor/popups/%d', $id),
			'metrics' => [
				'impressions' => $impressions,
				'dismissals' => $metrics['dismissals'] ?? 0,
				'clicks' => $metrics['clicks'] ?? 0,
				'conversions' => $conversions,
				'conversionRate' => $impressions > 0 ? round(($conversions / $impressions) * 100, 2) : 0.0,
			],
		];
	}

	/** @return array{0: Site|null, 1: JsonResponse|null, 2: User|null} */
	private function authorizeSite(): array
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return [null, $this->privateJson(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED), null];
		}

		if (!SiteRegistry::hasCurrent()) {
			return [null, $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST), null];
		}

		$site = SiteRegistry::getCurrent();
		$active = null !== $this->activationChecker ?
			$this->activationChecker->isActiveForSite(PopupsAndBannersBundle::PLUGIN_SLUG, $site) :
			in_array(PopupsAndBannersBundle::PLUGIN_SLUG, $site->getEnabledPlugins(), true);
		if (!$active) {
			return [null, $this->privateJson(['error' => 'Plugin is not active on this site.'], Response::HTTP_FORBIDDEN), null];
		}

		if (!$this->siteAccessPolicy->isGlobalAdmin($user) && !$this->siteAccessPolicy->hasSiteRole($user, $site, 'ROLE_SITE_MANAGER')) {
			return [null, $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN), null];
		}

		return [$site, null, $user];
	}

	private function loadSiteCampaign(int $siteId, int $id): ?PopupCampaign
	{
		$campaign = $this->repository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$campaign instanceof PopupCampaign || (int) $campaign->getSiteId() !== $siteId) {
			return null;
		}

		return $campaign;
	}

	/** @return array<string, mixed>|null */
	private function decodeJson(Request $request): ?array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : null;
	}

	private function sanitizeSlug(string $raw): string
	{
		$slug = strtolower(trim($raw));
		if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,127}$/', $slug)) {
			return '';
		}

		return $slug;
	}

	/** @return array{0: \DateTimeImmutable|null, 1: string|null} */
	private function parseDateTime(mixed $value, string $field): array
	{
		if (null === $value || '' === $value) {
			return [null, null];
		}
		if (!is_string($value)) {
			return [null, sprintf('Field "%s" must be an ISO-8601 date string.', $field)];
		}
		try {
			return [new \DateTimeImmutable(trim($value)), null];
		} catch (\Throwable) {
			return [null, sprintf('Field "%s" is not a valid date/time.', $field)];
		}
	}

	/** @param array<string, mixed> $data */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = new JsonResponse($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
