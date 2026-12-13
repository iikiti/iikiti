<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ConsentManagement\Auditor\ConsentLeakAuditorService;
use iikiti\Extension\ConsentManagement\Entity\ConsentGroup;
use iikiti\Extension\ConsentManagement\Entity\ConsentGroupSite;
use iikiti\Extension\ConsentManagement\Entity\ConsentLeakFinding;
use iikiti\Extension\ConsentManagement\Entity\ConsentLeakScan;
use iikiti\Extension\ConsentManagement\Entity\ConsentServiceDefinition;
use iikiti\Extension\ConsentManagement\Repository\ConsentGroupRepository;
use iikiti\Extension\ConsentManagement\Repository\ConsentReceiptRepository;
use iikiti\Extension\ConsentManagement\Repository\ConsentServiceDefinitionRepository;
use iikiti\Extension\ConsentManagement\Service\BuiltinServiceCatalog;
use iikiti\Extension\ConsentManagement\Service\ConsentService;
use iikiti\Extension\ConsentManagement\Service\IabGvlSyncService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('consent-management')]
#[IsGranted('ROLE_ADMIN')]
final class ConsentAdminApiController extends AbstractController
{
	/** @var list<string> */
	private const ALLOWED_BLOCKING_MODES = ['script', 'iframe', 'cookie', 'all'];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ConsentService $consentService,
		private readonly ConsentServiceDefinitionRepository $serviceRepository,
		private readonly ConsentGroupRepository $groupRepository,
		private readonly ConsentReceiptRepository $receiptRepository,
		private readonly ConsentLeakAuditorService $leakAuditor,
		private readonly IabGvlSyncService $gvlSync,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[Route('/api/admin/privacy/services', name: 'api_admin_privacy_services_list', methods: ['GET'])]
	public function listServices(): JsonResponse
	{
		$ctx = $this->consentService->resolveGroupContext($this->site());
		$rows = array_map(
			static fn (ConsentServiceDefinition $s): array => $s->toArray(),
			$this->serviceRepository->findEnabledForGroup($ctx['group']?->getId()),
		);

		return new JsonResponse([
			'members' => $rows,
			'items' => $rows,
			'totalItems' => count($rows),
			'itemsPerPage' => max(1, count($rows)),
			'page' => 1,
			'builtinCatalog' => BuiltinServiceCatalog::all(),
		]);
	}

	#[Route('/api/admin/privacy/services', name: 'api_admin_privacy_services_create', methods: ['POST'])]
	public function createService(Request $request): JsonResponse
	{
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['serviceKey'] ?? null) || !is_string($data['name'] ?? null)) {
			return new JsonResponse(['error' => 'serviceKey and name are required.'], Response::HTTP_BAD_REQUEST);
		}
		$site = $this->site();
		$ctx = $this->consentService->resolveGroupContext($site);
		if (null === $ctx['group'] && !$this->isGlobalAdmin()) {
			return new JsonResponse(['error' => 'Only global administrators can create global consent service definitions.'], Response::HTTP_FORBIDDEN);
		}
		$category = is_string($data['category'] ?? null) && ConsentCategory::isValid($data['category']) ?
			$data['category'] :
			ConsentCategory::FUNCTIONAL;

		$blockingMode = is_string($data['blockingMode'] ?? null) && in_array($data['blockingMode'], self::ALLOWED_BLOCKING_MODES, true) ?
			$data['blockingMode'] :
			'all';

		$policyUrl = null;
		if (is_string($data['privacyPolicyUrl'] ?? null)) {
			$policyUrl = UriHelper::sanitizeWebUrl($data['privacyPolicyUrl'], ['https'], allowRootRelative: true, maxLength: 512);
		}

		// Always scope to current site's group (prevent arbitrary cross-tenant consentGroupId).
		$svc = new ConsentServiceDefinition(
			serviceKey: substr(trim($data['serviceKey']), 0, 64),
			name: substr(trim($data['name']), 0, 160),
			category: $category,
			consentGroupId: $ctx['group']?->getId(),
		);
		$svc->setDomains(is_array($data['domains'] ?? null) ? array_values(array_map('strval', array_slice($data['domains'], 0, 50))) : []);
		$svc->setIabVendorId(isset($data['iabVendorId']) && is_numeric($data['iabVendorId']) ? (int) $data['iabVendorId'] : null);
		$svc->setPrivacyPolicyUrl($policyUrl);
		$svc->setBlockingMode($blockingMode);
		$svc->setEnabled((bool) ($data['enabled'] ?? true));

		$this->entityManager->persist($svc);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created consent service "%s"', $svc->getServiceKey()),
			action: 'consent_config_updated',
			objectType: 'ConsentServiceDefinition',
			objectId: $svc->getId(),
			beforeState: null,
			afterState: $svc->toArray(),
			siteId: (int) ($site->getId() ?? 0),
		);

		return new JsonResponse($svc->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/api/admin/privacy/consent-groups', name: 'api_admin_privacy_groups_list', methods: ['GET'])]
	public function listGroups(): JsonResponse
	{
		$site = $this->site();
		$groups = $this->isGlobalAdmin() ?
			$this->groupRepository->findAll() :
			array_filter([$this->groupRepository->findForSiteId((int) ($site->getId() ?? 0))]);

		$items = [];
		foreach ($groups as $group) {
			$id = $group->getId();
			$items[] = [
				'id' => $id,
				'slug' => $group->getSlug(),
				'name' => $group->getName(),
				'cookieDomain' => $group->getCookieDomain(),
				'policyVersion' => $group->getPolicyVersion(),
				'siteIds' => null !== $id ? $this->groupRepository->findSiteIdsForGroup($id) : [],
			];
		}

		return new JsonResponse([
			'members' => $items,
			'items' => $items,
			'totalItems' => count($items),
			'itemsPerPage' => max(1, count($items)),
			'page' => 1,
		]);
	}

	#[Route('/api/admin/privacy/consent-groups', name: 'api_admin_privacy_groups_create', methods: ['POST'])]
	#[IsGranted('ROLE_SUPER_ADMIN')]
	public function createGroup(Request $request): JsonResponse
	{
		if (!$this->isGlobalAdmin()) {
			return new JsonResponse(['error' => 'Only global administrators can create consent groups.'], Response::HTTP_FORBIDDEN);
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['slug'] ?? null) || !is_string($data['name'] ?? null)) {
			return new JsonResponse(['error' => 'slug and name are required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteIds = is_array($data['siteIds'] ?? null) ? array_values(array_unique(array_map('intval', $data['siteIds']))) : [];
		$mappingRepo = $this->entityManager->getRepository(ConsentGroupSite::class);
		foreach ($siteIds as $sid) {
			if ($sid > 0 && null !== $mappingRepo->findOneBy(['siteId' => $sid])) {
				return new JsonResponse(['error' => sprintf('Site %d already belongs to a consent group.', $sid)], Response::HTTP_CONFLICT);
			}
		}

		$group = new ConsentGroup(substr(trim($data['slug']), 0, 64), substr(trim($data['name']), 0, 160));
		$group->setCookieDomain(is_string($data['cookieDomain'] ?? null) && '' !== trim($data['cookieDomain']) ? substr(trim($data['cookieDomain']), 0, 255) : null);
		$group->setPolicyVersion(max(1, (int) ($data['policyVersion'] ?? 1)));
		$this->entityManager->persist($group);
		$this->entityManager->flush();

		if (null !== $group->getId()) {
			foreach ($siteIds as $sid) {
				if ($sid > 0) {
					$this->entityManager->persist(new ConsentGroupSite($group->getId(), $sid));
				}
			}
			$this->entityManager->flush();
		}

		$this->auditRecorder->record(
			summary: sprintf('Created consent group "%s"', $group->getSlug()),
			action: 'consent_group_updated',
			objectType: 'ConsentGroup',
			objectId: $group->getId(),
			beforeState: null,
			afterState: ['slug' => $group->getSlug(), 'siteIds' => $siteIds],
			siteId: (int) ($this->site()->getId() ?? 0),
		);

		return new JsonResponse(['id' => $group->getId(), 'slug' => $group->getSlug(), 'siteIds' => $siteIds], Response::HTTP_CREATED);
	}

	#[Route('/api/admin/privacy/consent-log', name: 'api_admin_privacy_consent_log', methods: ['GET'])]
	public function consentLog(Request $request): JsonResponse
	{
		$siteId = (int) ($this->site()->getId() ?? 0);
		$page = max(1, (int) $request->query->get('page', 1));
		$limit = max(1, min(100, (int) $request->query->get('itemsPerPage', 25)));
		$search = $request->query->get('q');
		$framework = $request->query->get('framework');

		$rows = $this->receiptRepository->findForSite(
			$siteId,
			$page,
			$limit,
			is_string($search) ? $search : null,
			is_string($framework) ? $framework : null,
		);
		$items = array_map(static fn ($r): array => $r->toReceiptArray(), $rows);
		$total = $this->receiptRepository->countForSite($siteId);

		return new JsonResponse([
			'members' => $items,
			'items' => $items,
			'totalItems' => $total,
			'total' => $total,
			'itemsPerPage' => $limit,
			'page' => $page,
		]);
	}

	#[Route('/api/admin/privacy/consent-log/export', name: 'api_admin_privacy_consent_log_export', methods: ['GET'])]
	public function exportConsentLog(): JsonResponse
	{
		$siteId = (int) ($this->site()->getId() ?? 0);
		$rows = $this->receiptRepository->findForSite($siteId, 1, 200);
		$payload = array_map(static fn ($r): array => $r->toReceiptArray(), $rows);

		$this->auditRecorder->record(
			summary: sprintf('Exported %d consent receipts for site %d', count($payload), $siteId),
			action: 'consent_receipt_exported',
			objectType: 'ConsentReceipt',
			objectId: null,
			beforeState: null,
			afterState: ['count' => count($payload)],
			siteId: $siteId,
		);

		return new JsonResponse(['exportedAt' => new \DateTimeImmutable()->format(\DateTimeInterface::ATOM), 'items' => $payload]);
	}

	#[Route('/api/admin/privacy/leak-audit/scan', name: 'api_admin_privacy_leak_scan', methods: ['POST'])]
	public function runLeakScan(Request $request): JsonResponse
	{
		$data = json_decode($request->getContent(), true);
		$urls = is_array($data['urls'] ?? null) && [] !== $data['urls'] ?
			array_values(array_map('strval', array_slice($data['urls'], 0, 20))) :
			['/'];

		$result = $this->leakAuditor->scanSite($this->site(), $urls);

		return new JsonResponse($result, Response::HTTP_CREATED);
	}

	#[Route('/api/admin/privacy/leak-audit/scans', name: 'api_admin_privacy_leak_scans', methods: ['GET'])]
	public function listLeakScans(): JsonResponse
	{
		$siteId = (int) ($this->site()->getId() ?? 0);
		$scans = array_map(
			static fn (ConsentLeakScan $s): array => $s->toArray(),
			$this->entityManager->getRepository(ConsentLeakScan::class)->findBy(['siteId' => $siteId], ['startedAt' => 'DESC'], 25),
		);
		$findings = array_map(
			static fn (ConsentLeakFinding $f): array => $f->toArray(),
			$this->entityManager->getRepository(ConsentLeakFinding::class)->findBy(['siteId' => $siteId], ['lastSeenAt' => 'DESC'], 100),
		);

		return new JsonResponse([
			'members' => $scans,
			'scans' => $scans,
			'totalItems' => count($scans),
			'itemsPerPage' => max(1, count($scans)),
			'page' => 1,
			'findings' => $findings,
		]);
	}

	#[Route('/api/admin/privacy/leak-audit/findings/{id}', name: 'api_admin_privacy_leak_finding_patch', methods: ['PATCH'])]
	public function triageFinding(int $id, Request $request): JsonResponse
	{
		$siteId = (int) ($this->site()->getId() ?? 0);
		$finding = $this->entityManager->getRepository(ConsentLeakFinding::class)->find($id);
		if (!$finding instanceof ConsentLeakFinding || $finding->getSiteId() !== $siteId) {
			return new JsonResponse(['error' => 'Finding not found.'], Response::HTTP_NOT_FOUND);
		}
		$data = json_decode($request->getContent(), true);
		$status = is_array($data) && is_string($data['status'] ?? null) ? $data['status'] : '';
		if (!in_array($status, ['open', 'acknowledged', 'resolved'], true)) {
			return new JsonResponse(['error' => 'Invalid status.'], Response::HTTP_BAD_REQUEST);
		}
		$finding->setStatus($status);
		$this->entityManager->flush();

		return new JsonResponse($finding->toArray());
	}

	#[Route('/api/admin/privacy/gvl/sync', name: 'api_admin_privacy_gvl_sync', methods: ['POST'])]
	public function syncGvl(): JsonResponse
	{
		if (!$this->isGlobalAdmin()) {
			return new JsonResponse(['error' => 'Only global administrators can sync the IAB Global Vendor List.'], Response::HTTP_FORBIDDEN);
		}
		try {
			return new JsonResponse($this->gvlSync->sync());
		} catch (\Throwable $e) {
			$this->logger?->error('IAB GVL sync failed', ['exception' => $e]);

			return new JsonResponse(['error' => 'Unable to sync IAB Global Vendor List.'], Response::HTTP_BAD_GATEWAY);
		}
	}

	private function isGlobalAdmin(): bool
	{
		$user = $this->getUser();

		return $user instanceof User && null !== $this->siteAccessPolicy && $this->siteAccessPolicy->isGlobalAdmin($user);
	}

	private function site(): Site
	{
		if (!SiteRegistry::hasCurrent()) {
			throw new NotFoundHttpException('No site.');
		}

		return SiteRegistry::getCurrent();
	}
}
