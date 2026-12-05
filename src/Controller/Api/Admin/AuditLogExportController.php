<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditLogExporter;
use iikiti\CMS\Audit\AuditLogFilter;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_ADMIN')]
final readonly class AuditLogExportController
{
	public function __construct(
		private AuditLogExporter $exporter,
		private SudoModeGuard $sudoModeGuard,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
		private LockFactory $lockFactory,
		#[Autowire(service: 'limiter.audit_log_export')]
		private RateLimiterFactory $exportRateLimiter,
		private EntityManagerInterface $entityManager,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('/api/admin/audit-logs/export', name: 'api_admin_audit_logs_export', methods: ['GET'])]
	public function export(Request $request): Response
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authentication required.');
		}

		$this->sudoModeGuard->requireRecentAuthentication();

		$limiter = $this->exportRateLimiter->create('audit_export_'.($user->getId() ?? 'anon'));
		if (!$limiter->consume(1)->isAccepted()) {
			throw new TooManyRequestsHttpException(60, 'Audit log export rate limit exceeded. Please wait before retrying.');
		}

		$isGlobalAdmin = $this->siteAccessPolicy->isGlobalAdmin($user);
		$enforcedSiteId = null;
		if (!$isGlobalAdmin) {
			if (!SiteRegistry::hasCurrent()) {
				throw new AccessDeniedHttpException('Site context required for non-global audit log export.');
			}
			$currentSite = SiteRegistry::getCurrent();
			$currentSiteId = null !== $currentSite->getId() ? (int) $currentSite->getId() : 0;
			if ($currentSiteId <= 0 || !$this->siteAccessPolicy->canManageSite($user, $currentSite, ['ROLE_ADMIN', 'ROLE_SYSTEM'])) {
				throw new AccessDeniedHttpException('You do not have permission to export audit logs for this site.');
			}
			$enforcedSiteId = $currentSiteId;
		}

		$format = $request->query->getString('format', AuditLogExporter::FORMAT_NDJSON);
		$bundleManifest = '0' !== $request->query->getString('bundle', '1');

		try {
			$filter = AuditLogFilter::fromArray($request->query->all(), $enforcedSiteId);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		}

		$userLock = $this->lockFactory->createLock('audit_export_user_'.($user->getId() ?? 0), 120.0);
		if (!$userLock->acquire()) {
			throw new TooManyRequestsHttpException(30, 'An audit log export is already in progress for your account.');
		}

		try {
			$result = $this->exporter->exportToTempFile(
				filter: $filter,
				format: $format,
				bundleManifest: $bundleManifest,
				exportedBy: [
					'type' => 'user',
					'userId' => $user->getId(),
					'username' => $user->getUserIdentifier(),
				],
			);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		} catch (\OverflowException $e) {
			throw new UnprocessableEntityHttpException($e->getMessage(), $e);
		} finally {
			$userLock->release();
		}

		// Persist the audit_exported event before sending the file.
		try {
			$this->auditRecorder?->record(
				summary: sprintf('Exported %d audit log event(s) as %s', (int) $result['manifest']['rowCount'], $format),
				action: 'audit_exported',
				objectType: 'AuditLogEntry',
				details: [
					'format' => $format,
					'bundle' => $bundleManifest,
					'filters' => $filter->toArray(),
					'rowCount' => $result['manifest']['rowCount'],
					'subEventCount' => $result['manifest']['subEventCount'],
					'sha256' => $result['manifest']['sha256'],
				],
				siteId: $enforcedSiteId,
			);
			$this->entityManager->flush();
		} catch (\Throwable $e) {
			@unlink($result['filePath']);
			throw $e;
		}

		$response = new BinaryFileResponse($result['filePath']);
		$response->deleteFileAfterSend(true);
		$response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $result['downloadName']);
		$response->headers->set('Content-Type', $result['contentType']);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('X-Content-Type-Options', 'nosniff');
		$response->headers->set('X-Content-SHA256', (string) $result['manifest']['sha256']);
		$response->headers->set('X-Export-Row-Count', (string) $result['manifest']['rowCount']);

		return $response;
	}
}
