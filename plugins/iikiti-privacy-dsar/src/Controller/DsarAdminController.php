<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Privacy\DataSubjectContributorRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequest;
use iikiti\Extension\PrivacyDsar\Entity\DsarRetentionPolicy;
use iikiti\Extension\PrivacyDsar\Message\ExecuteDsarRequestMessage;
use iikiti\Extension\PrivacyDsar\PrivacyDsarBundle;
use iikiti\Extension\PrivacyDsar\Repository\DsarRequestItemRepository;
use iikiti\Extension\PrivacyDsar\Repository\DsarRequestRepository;
use iikiti\Extension\PrivacyDsar\Repository\DsarRetentionPolicyRepository;
use iikiti\Extension\PrivacyDsar\Repository\DsarRetentionRunRepository;
use iikiti\Extension\PrivacyDsar\Service\DsarExportPackageBuilder;
use iikiti\Extension\PrivacyDsar\Service\DsarRequestManager;
use iikiti\Extension\PrivacyDsar\Service\PrivacyDsarSettings;
use iikiti\Extension\PrivacyDsar\Service\RetentionPolicyRunner;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(PrivacyDsarBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_ADMIN')]
#[Route('/api/admin/privacy/dsar')]
final readonly class DsarAdminController
{
	public function __construct(
		private DsarRequestRepository $requests,
		private DsarRequestItemRepository $items,
		private DsarRetentionPolicyRepository $policies,
		private DsarRetentionRunRepository $runs,
		private DsarRequestManager $requestManager,
		private DsarExportPackageBuilder $packageBuilder,
		private RetentionPolicyRunner $retentionRunner,
		private DataSubjectContributorRegistry $contributors,
		private PrivacyDsarSettings $settings,
		private EntityManagerInterface $entityManager,
		private MessageBusInterface $messageBus,
		private SiteRegistry $siteRegistry,
		private SudoModeGuard $sudoModeGuard,
		private Security $security,
		private AuditRecorder $auditRecorder,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[Route('/requests', name: 'api_admin_privacy_dsar_requests_list', methods: ['GET'])]
	public function listRequests(Request $request): JsonResponse
	{
		$siteId = $this->resolveAuthorizedSiteId($request->query->get('siteId'));
		$status = $request->query->get('status');
		$type = $request->query->get('requestType');
		$overdue = filter_var($request->query->get('overdue', false), FILTER_VALIDATE_BOOLEAN);

		$list = $this->requests->listFiltered(
			siteId: $siteId,
			status: \is_string($status) ? $status : null,
			requestType: \is_string($type) ? $type : null,
			overdueOnly: $overdue,
		);

		return new JsonResponse([
			'requests' => array_map(static fn (DsarRequest $r): array => $r->toSummaryArray(), $list),
		]);
	}

	#[Route('/requests', name: 'api_admin_privacy_dsar_requests_create', methods: ['POST'])]
	public function createRequest(Request $request): JsonResponse
	{
		$actor = $this->requireActor();
		$payload = $this->decodeJson($request);
		$siteId = $this->resolveAuthorizedSiteId($payload['siteId'] ?? null);
		$requestType = (string) ($payload['requestType'] ?? '');

		$legalHoldOverride = (bool) ($payload['legalHoldOverride'] ?? false);
		if ($legalHoldOverride) {
			if (!$this->isGlobalAdmin()) {
				throw new AccessDeniedHttpException('Setting legalHoldOverride requires global administrator privileges.');
			}
			$this->sudoModeGuard->requireRecentAuthentication();
		}

		try {
			$dsar = $this->requestManager->createAdminRequest(
				actor: $actor,
				siteId: $siteId,
				requestType: $requestType,
				subjectUserId: isset($payload['subjectUserId']) && is_numeric($payload['subjectUserId']) ? (int) $payload['subjectUserId'] : null,
				subjectEmail: isset($payload['subjectEmail']) && \is_string($payload['subjectEmail']) ? $payload['subjectEmail'] : null,
				subjectId: isset($payload['subjectId']) && \is_string($payload['subjectId']) ? $payload['subjectId'] : null,
				erasureStrategy: isset($payload['erasureStrategy']) && \is_string($payload['erasureStrategy']) ? $payload['erasureStrategy'] : null,
				legalHoldOverride: $legalHoldOverride,
				note: isset($payload['note']) && \is_string($payload['note']) ? $payload['note'] : null,
			);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		}

		return new JsonResponse(['request' => $dsar->toSummaryArray()], Response::HTTP_CREATED);
	}

	#[Route('/requests/{uuid}', name: 'api_admin_privacy_dsar_requests_get', methods: ['GET'])]
	public function getRequest(string $uuid): JsonResponse
	{
		$dsar = $this->getAuthorizedRequestOr404($uuid);
		$itemRows = array_map(static fn ($i): array => $i->toArray(), $this->items->findByRequest($dsar));

		return new JsonResponse([
			'request' => $dsar->toSummaryArray(),
			'items' => $itemRows,
			'proof' => $dsar->getProofJson(),
		]);
	}

	#[Route('/requests/{uuid}/approve', name: 'api_admin_privacy_dsar_requests_approve', methods: ['POST'])]
	public function approveRequest(string $uuid): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireActor();
		$dsar = $this->getAuthorizedRequestOr404($uuid);
		try {
			$updated = $this->requestManager->approveAndDispatch($dsar, $actor);
		} catch (\DomainException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		}

		return new JsonResponse(['request' => $updated->toSummaryArray()]);
	}

	#[Route('/requests/{uuid}/execute', name: 'api_admin_privacy_dsar_requests_execute', methods: ['POST'])]
	public function executeRequest(string $uuid): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$dsar = $this->getAuthorizedRequestOr404($uuid);
		if (!\in_array($dsar->getStatus(), [DsarRequest::STATUS_VERIFIED, DsarRequest::STATUS_FAILED], true)) {
			throw new BadRequestHttpException(sprintf('DSAR request in status "%s" cannot be executed.', $dsar->getStatus()));
		}
		$this->messageBus->dispatch(new ExecuteDsarRequestMessage($dsar->getRequestUuid()));

		return new JsonResponse(['request' => $dsar->toSummaryArray(), 'queued' => true], Response::HTTP_ACCEPTED);
	}

	#[Route('/requests/{uuid}/reject', name: 'api_admin_privacy_dsar_requests_reject', methods: ['POST'])]
	public function rejectRequest(string $uuid, Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireActor();
		$dsar = $this->getAuthorizedRequestOr404($uuid);
		$payload = $this->decodeJson($request);
		$reason = trim((string) ($payload['reason'] ?? ''));
		if ('' === $reason) {
			throw new BadRequestHttpException('A rejection reason is required.');
		}
		try {
			$updated = $this->requestManager->reject($dsar, $actor, $reason);
		} catch (\DomainException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		}

		return new JsonResponse(['request' => $updated->toSummaryArray()]);
	}

	#[Route('/requests/{uuid}/download', name: 'api_admin_privacy_dsar_requests_download', methods: ['GET'])]
	public function downloadExport(string $uuid): Response
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$dsar = $this->getAuthorizedRequestOr404($uuid);
		$relPath = $dsar->getExportArtifactPath();
		if (null === $relPath) {
			throw new NotFoundHttpException('No export package is available for this DSAR request.');
		}

		$absPath = $this->packageBuilder->resolveAbsolutePath($relPath);
		if (!is_file($absPath)) {
			throw new NotFoundHttpException('Export package file not found.');
		}

		$maxDownloads = $this->settings->getMaxExportDownloads($dsar->getSiteId());
		if (!$this->requestManager->consumeDownloadSlot($dsar, $maxDownloads)) {
			throw new AccessDeniedHttpException('Export download limit reached or package expired.');
		}

		$this->auditRecorder->record(
			summary: sprintf('Downloaded DSAR export package %s', $dsar->getRequestUuid()),
			action: 'dsar_export_downloaded',
			objectType: 'DsarRequest',
			objectId: $dsar->getId(),
			details: ['request_uuid' => $dsar->getRequestUuid(), 'site_id' => $dsar->getSiteId()],
			siteId: $dsar->getSiteId(),
		);

		$response = new BinaryFileResponse($absPath);
		$response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, sprintf('dsar-export-%s.zip', $dsar->getRequestUuid()));
		$response->headers->set('Content-Type', 'application/zip');
		$response->headers->set('X-Content-Type-Options', 'nosniff');
		$response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
		$response->headers->set('Referrer-Policy', 'no-referrer');
		$response->headers->set('X-Robots-Tag', 'noindex, nofollow');

		return $response;
	}

	#[Route('/requests/{uuid}/proof', name: 'api_admin_privacy_dsar_requests_proof', methods: ['GET'])]
	public function downloadProof(string $uuid): JsonResponse
	{
		$dsar = $this->getAuthorizedRequestOr404($uuid);
		if (null === $dsar->getProofJson()) {
			throw new NotFoundHttpException('Completion proof is not yet available.');
		}

		return new JsonResponse([
			'proofHash' => $dsar->getProofHash(),
			'proof' => $dsar->getProofJson(),
		]);
	}

	#[Route('/contributors', name: 'api_admin_privacy_dsar_contributors', methods: ['GET'])]
	public function listContributors(): JsonResponse
	{
		$list = [];
		foreach ($this->contributors->all() as $c) {
			$list[] = [
				'contributorKey' => $c->getContributorKey(),
				'pluginSlug' => $c->getPluginSlug(),
				'label' => $c->getLabel(),
				'priority' => $c->getExecutionPriority(),
				'categories' => array_map(static fn ($cat): array => $cat->toArray(), $c->getDataCategories()),
			];
		}

		return new JsonResponse(['contributors' => $list]);
	}

	#[Route('/retention/policies', name: 'api_admin_privacy_dsar_retention_policies_list', methods: ['GET'])]
	public function listRetentionPolicies(Request $request): JsonResponse
	{
		$siteId = $this->resolveAuthorizedSiteId($request->query->get('siteId'));
		$rows = array_map(static fn (DsarRetentionPolicy $p): array => $p->toArray(), $this->policies->findForSite($siteId));

		return new JsonResponse(['siteId' => $siteId, 'policies' => $rows]);
	}

	#[Route('/retention/policies', name: 'api_admin_privacy_dsar_retention_policies_upsert', methods: ['PUT'])]
	public function upsertRetentionPolicy(Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireActor();
		$payload = $this->decodeJson($request);
		$siteId = $this->resolveAuthorizedSiteId($payload['siteId'] ?? null);

		$contributorKey = trim((string) ($payload['contributorKey'] ?? ''));
		$categoryKey = trim((string) ($payload['categoryKey'] ?? ''));
		$contributor = $this->contributors->get($contributorKey);
		if (null === $contributor) {
			throw new BadRequestHttpException(sprintf('Unknown contributorKey "%s".', $contributorKey));
		}

		$descriptor = null;
		foreach ($contributor->getDataCategories() as $cat) {
			if ($cat->categoryKey === $categoryKey) {
				$descriptor = $cat;
				break;
			}
		}
		if (null === $descriptor) {
			throw new BadRequestHttpException(sprintf('Unknown categoryKey "%s" for contributor "%s".', $categoryKey, $contributorKey));
		}

		$days = (int) ($payload['retentionDays'] ?? ($descriptor->defaultRetentionDays ?? $descriptor->minRetentionDays));
		if ($days < $descriptor->minRetentionDays || $days > $descriptor->maxRetentionDays) {
			throw new BadRequestHttpException(sprintf('retentionDays must be between %d and %d.', $descriptor->minRetentionDays, $descriptor->maxRetentionDays));
		}

		$action = (string) ($payload['action'] ?? $descriptor->defaultAction->value);
		if (!\in_array($action, ['delete', 'anonymize'], true)) {
			throw new BadRequestHttpException('action must be "delete" or "anonymize".');
		}

		$policy = $this->policies->findOneByKey($siteId, $contributorKey, $categoryKey);
		if (!$policy instanceof DsarRetentionPolicy) {
			$policy = new DsarRetentionPolicy($siteId, $contributorKey, $categoryKey, $days, $action, $descriptor->legalBasis);
			$this->entityManager->persist($policy);
		} else {
			$policy->setRetentionDays($days)->setAction($action);
		}
		$policy->setEnabled((bool) ($payload['enabled'] ?? false))->
			setUpdatedByUserId(null !== $actor->getId() ? (int) $actor->getId() : null);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated retention policy %s/%s (site %d)', $contributorKey, $categoryKey, $siteId),
			action: 'dsar_retention_policy_updated',
			objectType: 'DsarRetentionPolicy',
			objectId: $policy->getId(),
			details: [
				'site_id' => $siteId,
				'contributor_key' => $contributorKey,
				'category_key' => $categoryKey,
				'enabled' => $policy->isEnabled(),
				'retention_days' => $days,
				'action' => $action,
			],
			siteId: $siteId,
		);

		return new JsonResponse(['policy' => $policy->toArray()]);
	}

	#[Route('/retention/run', name: 'api_admin_privacy_dsar_retention_run', methods: ['POST'])]
	public function runRetention(Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$payload = $this->decodeJson($request);
		$siteId = $this->resolveAuthorizedSiteId($payload['siteId'] ?? null);
		$dryRun = (bool) ($payload['dryRun'] ?? true);
		$contributor = isset($payload['contributorKey']) && \is_string($payload['contributorKey']) ? $payload['contributorKey'] : null;

		$run = $this->retentionRunner->run($siteId, $contributor, $dryRun, 'manual');

		return new JsonResponse(['run' => $run->toArray()]);
	}

	#[Route('/retention/runs', name: 'api_admin_privacy_dsar_retention_runs', methods: ['GET'])]
	public function listRetentionRuns(Request $request): JsonResponse
	{
		$siteId = $this->resolveAuthorizedSiteId($request->query->get('siteId'));
		$rows = array_map(static fn ($r): array => $r->toArray(), $this->runs->findRecent($siteId));

		return new JsonResponse(['runs' => $rows]);
	}

	private function resolveAuthorizedSiteId(mixed $requestedSiteId): int
	{
		$isSuperAdmin = $this->isGlobalAdmin();
		$currentSiteId = $this->siteRegistry->hasCurrent() ? (int) ($this->siteRegistry->getCurrent()->getId() ?? 0) : 0;

		if (null === $requestedSiteId || '' === $requestedSiteId) {
			if ($currentSiteId > 0) {
				return $currentSiteId;
			}
			if ($isSuperAdmin) {
				return 0;
			}
			throw new AccessDeniedHttpException('Global DSAR access requires ROLE_SUPER_ADMIN.');
		}

		if (!is_numeric($requestedSiteId)) {
			throw new BadRequestHttpException('siteId must be a non-negative integer.');
		}
		$siteId = (int) $requestedSiteId;
		if ($siteId < 0) {
			throw new BadRequestHttpException('siteId must be >= 0.');
		}
		if ($isSuperAdmin) {
			return $siteId;
		}
		if ($currentSiteId <= 0 || $siteId !== $currentSiteId) {
			throw new AccessDeniedHttpException('Site-scoped administrators may only access DSAR requests for their active site.');
		}

		return $siteId;
	}

	private function getAuthorizedRequestOr404(string $uuid): DsarRequest
	{
		$dsar = $this->requests->findByUuid($uuid);
		if (!$dsar instanceof DsarRequest) {
			throw new NotFoundHttpException('DSAR request not found.');
		}
		try {
			$this->resolveAuthorizedSiteId($dsar->getSiteId());
		} catch (AccessDeniedHttpException) {
			// Return 404 to prevent cross-tenant UUID existence oracle.
			throw new NotFoundHttpException('DSAR request not found.');
		}

		return $dsar;
	}

	private function isGlobalAdmin(): bool
	{
		$user = $this->security->getUser();

		return $user instanceof User && null !== $this->siteAccessPolicy && $this->siteAccessPolicy->isGlobalAdmin($user);
	}

	private function requireActor(): User
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authenticated CMS user required.');
		}

		return $user;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodeJson(Request $request): array
	{
		$raw = $request->getContent();
		if ('' === trim($raw)) {
			return [];
		}
		try {
			$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new BadRequestHttpException('Invalid JSON payload.', $e);
		}
		if (!\is_array($decoded)) {
			throw new BadRequestHttpException('JSON body must be an object.');
		}

		return $decoded;
	}
}
