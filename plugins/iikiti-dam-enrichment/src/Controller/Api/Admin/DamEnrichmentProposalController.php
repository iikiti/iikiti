<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Service\AssetSignedUrlService;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Service\DigitalAssetManager;
use iikiti\CMS\Service\DigitalAssetSerializer;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManagerInterface;
use iikiti\Extension\DamEnrichment\Entity\DamEnrichmentProposal;
use iikiti\Extension\DamEnrichment\Repository\DamEnrichmentProposalRepository;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfigResolver;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentProposalManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin API controller for listing, inspecting, editing, and triggering
 * AI DAM enrichment proposals. Enforces `ROLE_ADMIN` and per-asset
 * {@see DigitalAssetAccessPolicy::canManageAsset()}.
 */
#[AsController]
final class DamEnrichmentProposalController extends AbstractController
{
	private const MAX_UPDATE_BODY_BYTES = 1_048_576; // 1 MB

	public function __construct(
		private readonly DamEnrichmentProposalRepository $proposals,
		private readonly DamEnrichmentProposalManager $proposalManager,
		private readonly DigitalAssetRepository $assets,
		private readonly DigitalAssetAccessPolicy $accessPolicy,
		private readonly DigitalAssetSerializer $assetSerializer,
		private readonly DigitalAssetManager $assetManager,
		private readonly WorkflowInstanceManagerInterface $workflowInstances,
		private readonly DamEnrichmentConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly ?AssetSignedUrlService $signedUrlService = null,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('/api/admin/plugins/iikiti-dam-enrichment/proposals', name: 'api_admin_plugin_dam_enrichment_proposals_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$user = $this->requireAdmin();
		$this->assertPluginActive();

		$status = $request->query->get('status');
		$status = is_string($status) && in_array($status, DamEnrichmentProposal::ALLOWED_STATUSES, true) ? $status : null;
		$rawAssetId = $request->query->get('assetId');
		$assetId = null;
		if (null !== $rawAssetId && '' !== $rawAssetId) {
			if (1 !== preg_match('/^\d+$/D', $rawAssetId)) {
				return $this->json(['error' => 'assetId must be a positive integer.'], 422);
			}
			$assetId = $rawAssetId;
		}

		$page = max(1, $request->query->getInt('page', 1));
		$itemsPerPage = max(1, min(100, $request->query->getInt('itemsPerPage', 25)));

		if ($this->accessPolicy->isGlobalAdmin($user)) {
			$result = $this->proposals->findPaginated($status, $assetId, $page, $itemsPerPage);
			$assetsById = $this->loadAssetsById($result['items']);
			$visible = [];
			foreach ($result['items'] as $proposal) {
				$asset = $assetsById[(string) $proposal->getAssetId()] ?? null;
				if ($asset instanceof AbstractDigitalAsset) {
					$visible[] = $this->serializeProposal($proposal, $asset);
				}
			}

			return $this->json([
				'items' => $visible,
				'total' => $result['total'],
				'page' => $page,
				'itemsPerPage' => $itemsPerPage,
			]);
		}

		// Site-scoped admins: filter all matching proposals in manageable scope so
		// neither `total` nor page boundaries leak other sites' assets.
		$allMatching = $this->proposals->findPaginated($status, $assetId, 1, 500)['items'];
		$assetsById = $this->loadAssetsById($allMatching);
		$manageable = [];
		foreach ($allMatching as $proposal) {
			$asset = $assetsById[(string) $proposal->getAssetId()] ?? null;
			if ($asset instanceof AbstractDigitalAsset && $this->accessPolicy->canManageAsset($user, $asset)) {
				$manageable[] = $this->serializeProposal($proposal, $asset);
			}
		}

		$total = count($manageable);
		$slice = array_slice($manageable, ($page - 1) * $itemsPerPage, $itemsPerPage);

		return $this->json([
			'items' => $slice,
			'total' => $total,
			'page' => $page,
			'itemsPerPage' => $itemsPerPage,
		]);
	}

	#[Route('/api/admin/plugins/iikiti-dam-enrichment/proposals/{id}', name: 'api_admin_plugin_dam_enrichment_proposals_show', methods: ['GET'], requirements: ['id' => '\\d+'])]
	public function show(int $id): JsonResponse
	{
		$user = $this->requireAdmin();
		$this->assertPluginActive();

		$proposal = $this->proposals->find($id);
		if (!$proposal instanceof DamEnrichmentProposal) {
			return $this->json(['error' => 'Enrichment proposal not found.'], 404);
		}

		$asset = $this->assets->find($proposal->getAssetId());
		if (!$asset instanceof AbstractDigitalAsset || !$this->accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Enrichment proposal not found.'], 404);
		}

		return $this->json($this->serializeProposal($proposal, $asset, includeDetails: true, user: $user));
	}

	#[Route('/api/admin/plugins/iikiti-dam-enrichment/proposals/by-instance/{instanceId}', name: 'api_admin_plugin_dam_enrichment_proposals_by_instance', methods: ['GET'], requirements: ['instanceId' => '\\d+'])]
	public function showByInstance(int $instanceId): JsonResponse
	{
		$user = $this->requireAdmin();
		$this->assertPluginActive();

		$proposal = $this->proposals->findByWorkflowInstanceId($instanceId);
		if (!$proposal instanceof DamEnrichmentProposal) {
			return $this->json(['error' => 'Enrichment proposal not found for this workflow instance.'], 404);
		}

		$asset = $this->assets->find($proposal->getAssetId());
		if (!$asset instanceof AbstractDigitalAsset || !$this->accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Enrichment proposal not found.'], 404);
		}

		return $this->json($this->serializeProposal($proposal, $asset, includeDetails: true, user: $user));
	}

	#[Route('/api/admin/plugins/iikiti-dam-enrichment/proposals/{id}', name: 'api_admin_plugin_dam_enrichment_proposals_update', methods: ['PUT'], requirements: ['id' => '\\d+'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$user = $this->requireAdmin();
		$this->assertPluginActive();

		$proposal = $this->proposals->find($id);
		if (!$proposal instanceof DamEnrichmentProposal) {
			return $this->json(['error' => 'Enrichment proposal not found.'], 404);
		}

		$asset = $this->assets->find($proposal->getAssetId());
		if (!$asset instanceof AbstractDigitalAsset || !$this->accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Enrichment proposal not found.'], 404);
		}

		$rawBody = $request->getContent();
		if (strlen($rawBody) > self::MAX_UPDATE_BODY_BYTES) {
			return $this->json(['error' => 'Request body exceeds 1 MB limit.'], 413);
		}
		$payload = json_decode($rawBody, true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Request body must be a JSON object.'], 422);
		}

		try {
			$updated = $this->proposalManager->updatePendingProposal($proposal, $payload);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], 422);
		} catch (\LogicException $exception) {
			return $this->json(['error' => $exception->getMessage()], 409);
		}

		return $this->json($this->serializeProposal($updated, $asset, includeDetails: true, user: $user));
	}

	#[Route('/api/admin/plugins/iikiti-dam-enrichment/assets/{assetId}/enrich', name: 'api_admin_plugin_dam_enrichment_trigger', methods: ['POST'], requirements: ['assetId' => '\\d+'])]
	public function triggerEnrichment(int $assetId): JsonResponse
	{
		$user = $this->requireAdmin();
		$this->assertPluginActive();

		$asset = $this->assets->find($assetId);
		if (!$asset instanceof AbstractDigitalAsset || !$this->accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Asset not found.'], 404);
		}
		if (!$asset instanceof UploadedDigitalAsset) {
			return $this->json(['error' => 'Only uploaded assets can be enriched.'], 422);
		}

		$this->assetManager->queueProcessing($asset, resetCompletedWorkflows: true);

		$this->auditRecorder?->record(
			summary: sprintf('Triggered DAM AI enrichment for asset #%s', (string) $asset->getId()),
			action: 'dam_enrichment_triggered',
			objectType: 'digital_asset',
			objectId: $asset->getId(),
		);

		return $this->json([
			'queued' => true,
			'assetId' => $asset->getId(),
		], 202);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function serializeProposal(
		DamEnrichmentProposal $proposal,
		AbstractDigitalAsset $asset,
		bool $includeDetails = false,
		?User $user = null,
	): array {
		$data = [
			'id' => $proposal->getId(),
			'assetId' => $proposal->getAssetId(),
			'workflowInstanceId' => $proposal->getWorkflowInstanceId(),
			'status' => $proposal->getStatus(),
			'assetVersion' => $proposal->getAssetVersion(),
			'assetChecksum' => $proposal->getAssetChecksum(),
			'stale' => null !== $proposal->getAssetChecksum() && null !== $asset->getChecksum() && $proposal->getAssetChecksum() !== $asset->getChecksum(),
			'targetLocales' => $proposal->getTargetLocales(),
			'proposedAlt' => $proposal->getProposedAlt() ?? (object) [],
			'proposedDescription' => $proposal->getProposedDescription() ?? (object) [],
			'proposedTags' => $proposal->getProposedTags() ?? [],
			'proposedOcrText' => $proposal->getProposedOcrText(),
			'ocrEngine' => $proposal->getOcrEngine(),
			'provider' => $proposal->getProvider(),
			'model' => $proposal->getModel(),
			'decorativeSuggested' => $proposal->isDecorativeSuggested(),
			'reviewNotes' => $proposal->getReviewNotes(),
			'reviewedByUserId' => $proposal->getReviewedByUserId(),
			'reviewedAt' => $proposal->getReviewedAt()?->format(\DateTimeInterface::ATOM),
			'createdAt' => $proposal->getCreatedAt()->format(\DateTimeInterface::ATOM),
			'updatedAt' => $proposal->getUpdatedAt()->format(\DateTimeInterface::ATOM),
			'asset' => [
				'id' => $asset->getId(),
				'title' => $asset->getTitle(),
				'mimeType' => $asset->getMimeType(),
				'visibility' => $asset->getVisibility(),
				'publicToken' => $asset->getPublicToken(),
				'currentVersion' => $asset->getCurrentVersion(),
			],
		];

		if ($includeDetails) {
			$data['assetDetail'] = $this->assetSerializer->serialize($asset, null, false);
			$data['previewUrl'] = $this->resolvePreviewUrl($asset);
			$instanceId = $proposal->getWorkflowInstanceId();
			if (null !== $instanceId && null !== $user) {
				$instance = $this->workflowInstances->find($instanceId);
				if ($instance instanceof WorkflowInstance) {
					$data['workflow'] = [
						'id' => $instance->getId(),
						'executionState' => $instance->getExecutionState(),
						'marking' => $instance->getMarking(),
						'enabledTransitions' => array_values(array_unique(array_column(
							$this->workflowInstances->getEnabledTransitionMetadata($instance, $user),
							'name',
						))),
					];
				}
			}
		}

		return $data;
	}

	private function requireAdmin(): User
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			throw new AccessDeniedHttpException('Administrator privileges are required.');
		}

		return $user;
	}

	private function assertPluginActive(): void
	{
		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(DamEnrichmentConfig::PLUGIN_SLUG, $application)) {
			throw $this->createNotFoundException('Plugin is not active.');
		}
	}

	/**
	 * @param list<DamEnrichmentProposal> $proposals
	 *
	 * @return array<string,AbstractDigitalAsset>
	 */
	private function loadAssetsById(array $proposals): array
	{
		$ids = [];
		foreach ($proposals as $proposal) {
			$ids[(string) $proposal->getAssetId()] = $proposal->getAssetId();
		}
		if ([] === $ids) {
			return [];
		}

		$byId = [];
		foreach ($this->assets->findBy(['id' => array_values($ids)]) as $asset) {
			$id = $asset->getId();
			if (null !== $id) {
				$byId[(string) $id] = $asset;
			}
		}

		return $byId;
	}

	private function resolvePreviewUrl(AbstractDigitalAsset $asset): ?string
	{
		if (!str_starts_with(strtolower($asset->getMimeType()), 'image/')) {
			return null;
		}
		if (!$asset->isEffectivelyPrivate()) {
			return '/assets/'.$asset->getPublicToken().'/preview';
		}

		$site = null;
		if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$currentSite = SiteRegistry::getCurrent();
			if ($asset->grantsAccessTo($currentSite)) {
				$site = $currentSite;
			}
		}
		if (!$site instanceof Site) {
			foreach ($asset->getAccessSites() as $granted) {
				$site = $granted;
				break;
			}
		}

		if ($site instanceof Site && null !== $this->signedUrlService) {
			return $this->signedUrlService->generate($asset, $site, 'preview', 300, 'inline')['url'];
		}

		return '/assets/'.$asset->getPublicToken().'/preview';
	}
}
