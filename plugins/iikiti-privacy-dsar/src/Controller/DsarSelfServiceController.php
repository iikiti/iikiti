<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Controller;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequest;
use iikiti\Extension\PrivacyDsar\PrivacyDsarBundle;
use iikiti\Extension\PrivacyDsar\Repository\DsarRequestRepository;
use iikiti\Extension\PrivacyDsar\Service\DsarExportPackageBuilder;
use iikiti\Extension\PrivacyDsar\Service\DsarRequestManager;
use iikiti\Extension\PrivacyDsar\Service\PrivacyDsarSettings;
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
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(PrivacyDsarBundle::PLUGIN_SLUG)]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/me/privacy/dsar')]
final readonly class DsarSelfServiceController
{
	public function __construct(
		private DsarRequestRepository $requests,
		private DsarRequestManager $requestManager,
		private DsarExportPackageBuilder $packageBuilder,
		private PrivacyDsarSettings $settings,
		private SiteRegistry $siteRegistry,
		private SudoModeGuard $sudoModeGuard,
		private Security $security,
		private AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'api_me_privacy_dsar_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$user = $this->requireUser();
		$siteId = $this->requireCurrentSiteId();
		if (!$this->settings->isSelfServiceEnabled($siteId)) {
			throw new NotFoundHttpException('Self-service DSAR is not enabled on this site.');
		}

		$rows = $this->requests->findBySubjectUser((int) $user->getId(), $siteId);

		return new JsonResponse([
			'requests' => array_map(static fn (DsarRequest $r): array => $r->toSummaryArray(), $rows),
		]);
	}

	#[Route('', name: 'api_me_privacy_dsar_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$siteId = $this->requireCurrentSiteId();
		if (!$this->settings->isSelfServiceEnabled($siteId)) {
			throw new NotFoundHttpException('Self-service DSAR is not enabled on this site.');
		}

		$raw = $request->getContent();
		try {
			$payload = '' !== trim($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : [];
		} catch (\JsonException $e) {
			throw new BadRequestHttpException('Invalid JSON payload.', $e);
		}
		if (!\is_array($payload)) {
			throw new BadRequestHttpException('JSON body must be an object.');
		}

		$requestType = (string) ($payload['requestType'] ?? '');
		if (DsarRequest::TYPE_ERASURE === $requestType) {
			$this->sudoModeGuard->requireRecentAuthentication();
		}

		try {
			$dsar = $this->requestManager->createSelfServiceRequest(
				user: $user,
				siteId: $siteId,
				requestType: $requestType,
				note: isset($payload['note']) && \is_string($payload['note']) ? mb_substr($payload['note'], 0, 500) : null,
			);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		}

		return new JsonResponse(['request' => $dsar->toSummaryArray()], Response::HTTP_CREATED);
	}

	#[Route('/{uuid}/download', name: 'api_me_privacy_dsar_download', methods: ['GET'])]
	public function download(string $uuid): Response
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$user = $this->requireUser();
		$siteId = $this->requireCurrentSiteId();
		if (!$this->settings->isSelfServiceEnabled($siteId)) {
			throw new NotFoundHttpException('Self-service DSAR is not enabled on this site.');
		}

		$dsar = $this->requests->findByUuid($uuid);
		if (!$dsar instanceof DsarRequest || $dsar->getSubjectUserId() !== (int) $user->getId() || $dsar->getSiteId() !== $siteId) {
			throw new NotFoundHttpException('DSAR export not found.');
		}

		$relPath = $dsar->getExportArtifactPath();
		if (null === $relPath) {
			throw new NotFoundHttpException('Export package is not available.');
		}

		$absPath = $this->packageBuilder->resolveAbsolutePath($relPath);
		if (!is_file($absPath)) {
			throw new NotFoundHttpException('Export package file not found.');
		}

		$maxDownloads = $this->settings->getMaxExportDownloads($siteId);
		if (!$this->requestManager->consumeDownloadSlot($dsar, $maxDownloads)) {
			throw new AccessDeniedHttpException('Export download limit reached or package expired.');
		}

		$this->auditRecorder->record(
			summary: sprintf('Self-service download of DSAR export %s', $dsar->getRequestUuid()),
			action: 'dsar_export_downloaded',
			objectType: 'DsarRequest',
			objectId: $dsar->getId(),
			details: ['request_uuid' => $dsar->getRequestUuid(), 'site_id' => $siteId],
			siteId: $siteId,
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

	private function requireUser(): User
	{
		$user = $this->security->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			throw new AccessDeniedHttpException('Authenticated CMS user required.');
		}

		return $user;
	}

	private function requireCurrentSiteId(): int
	{
		if (!$this->siteRegistry->hasCurrent() || null === $this->siteRegistry->getCurrent()->getId()) {
			throw new NotFoundHttpException('Active site context is required for self-service DSAR.');
		}

		return (int) $this->siteRegistry->getCurrent()->getId();
	}
}
