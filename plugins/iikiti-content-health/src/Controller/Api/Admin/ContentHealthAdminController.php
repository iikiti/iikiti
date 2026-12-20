<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\EntityReferenceRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\ContentHealth\Entity\ContentHealthBrokenLink;
use iikiti\Extension\ContentHealth\Entity\ContentHealthLinkScan;
use iikiti\Extension\ContentHealth\Entity\ContentHealthNotFoundIssue;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewPolicy;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;
use iikiti\Extension\ContentHealth\Message\RunLinkScanMessage;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use iikiti\Extension\ContentHealth\Service\ContentStalenessEvaluator;
use iikiti\Extension\ContentHealth\Service\InternalNotFoundMonitorService;
use iikiti\Extension\ContentHealth\Service\WcagBlockTreeAnalyzer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/content-health')]
#[IsGranted('ROLE_EDITOR')]
final class ContentHealthAdminController extends AbstractController
{
	/** @var list<string> */
	private const EDITOR_ROLES = ['ROLE_EDITOR', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	/** @var list<string> */
	private const ADMIN_ROLES = ['ROLE_ADMIN', 'ROLE_SYSTEM'];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SiteRepository $sites,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly PluginActivationChecker $activationChecker,
		private readonly ContentHealthSettings $settings,
		private readonly ContentStalenessEvaluator $stalenessEvaluator,
		private readonly InternalNotFoundMonitorService $notFoundMonitor,
		private readonly WcagBlockTreeAnalyzer $wcagAnalyzer,
		private readonly AuditRecorder $audit,
		private readonly MessageBusInterface $messageBus,
		private readonly EntityReferenceRepository $entityReferences,
	) {
	}

	#[Route('/summary', name: 'api_admin_content_health_summary', methods: ['GET'])]
	public function summary(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		$openBroken = $this->entityManager->getRepository(ContentHealthBrokenLink::class)->count([
			'siteId' => $siteId,
			'status' => ContentHealthBrokenLink::STATUS_OPEN,
		]);
		$openNotFound = $this->entityManager->getRepository(ContentHealthNotFoundIssue::class)->count([
			'siteId' => $siteId,
			'status' => ContentHealthNotFoundIssue::STATUS_OPEN,
		]);
		$policiesCount = $this->entityManager->getRepository(ContentHealthReviewPolicy::class)->count([
			'siteId' => $siteId,
			'enabled' => true,
		]);
		$lastScan = $this->entityManager->getRepository(ContentHealthLinkScan::class)->findOneBy(
			['siteId' => $siteId],
			['createdAt' => 'DESC'],
		);

		$openBrokenReferences = $this->entityReferences->countBroken($siteId);

		return $this->json([
			'siteId' => $siteId,
			'openBrokenLinks' => $openBroken,
			'openBrokenReferences' => $openBrokenReferences,
			'openNotFoundCount' => $openNotFound,
			'activePoliciesCount' => $policiesCount,
			'lastScan' => $lastScan instanceof ContentHealthLinkScan ? $lastScan->toArray() : null,
			'settings' => $this->settings->forSite($site),
		]);
	}

	#[Route('/broken-links', name: 'api_admin_content_health_broken_links', methods: ['GET'])]
	public function brokenLinks(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$status = $request->query->getString('status', ContentHealthBrokenLink::STATUS_OPEN);
		$criteria = ['siteId' => $siteId];
		if ('all' !== $status) {
			$criteria['status'] = $status;
		}
		$scope = $request->query->getString('linkScope', '');
		if (in_array($scope, [ContentHealthBrokenLink::SCOPE_INTERNAL, ContentHealthBrokenLink::SCOPE_EXTERNAL], true)) {
			$criteria['linkScope'] = $scope;
		}

		$items = $this->entityManager->getRepository(ContentHealthBrokenLink::class)->findBy($criteria, ['lastCheckedAt' => 'DESC'], 200);

		return $this->json([
			'items' => array_map(static fn (ContentHealthBrokenLink $b): array => $b->toArray(), $items),
		]);
	}

	#[Route('/broken-links/{id}/{action}', name: 'api_admin_content_health_broken_link_action', requirements: ['action' => 'ignore|reopen'], methods: ['POST'])]
	public function brokenLinkAction(Request $request, int $id, string $action): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$link = $this->entityManager->find(ContentHealthBrokenLink::class, $id);
		if (!$link instanceof ContentHealthBrokenLink || $link->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$link->setStatus('ignore' === $action ? ContentHealthBrokenLink::STATUS_IGNORED : ContentHealthBrokenLink::STATUS_OPEN);
		$this->entityManager->flush();

		if ('ignore' === $action) {
			$this->audit->record(
				action: 'health_link_ignore',
				summary: sprintf('Ignored broken link #%d (%s)', $id, $link->getTargetUrl()),
				objectType: 'ContentHealthBrokenLink',
				objectId: $id,
				siteId: $siteId,
			);
		} else {
			$this->audit->record(
				action: 'health_link_resolve',
				summary: sprintf('Reopened broken link #%d (%s)', $id, $link->getTargetUrl()),
				objectType: 'ContentHealthBrokenLink',
				objectId: $id,
				siteId: $siteId,
			);
		}

		return $this->json($link->toArray());
	}

	#[Route('/scans', name: 'api_admin_content_health_scans_list', methods: ['GET'])]
	public function listScans(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$scans = $this->entityManager->getRepository(ContentHealthLinkScan::class)->findBy(
			['siteId' => (int) $site->getId()],
			['createdAt' => 'DESC'],
			25,
		);

		return $this->json(['items' => array_map(static fn (ContentHealthLinkScan $s): array => $s->toArray(), $scans)]);
	}

	#[Route('/scans', name: 'api_admin_content_health_scans_trigger', methods: ['POST'])]
	public function triggerScan(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$this->messageBus->dispatch(new RunLinkScanMessage($siteId, 'manual'));

		return $this->json(['ok' => true, 'queued' => true, 'siteId' => $siteId], Response::HTTP_ACCEPTED);
	}

	#[Route('/policies', name: 'api_admin_content_health_policies_list', methods: ['GET'])]
	public function listPolicies(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$policies = $this->entityManager->getRepository(ContentHealthReviewPolicy::class)->findBy(
			['siteId' => (int) $site->getId()],
			['priority' => 'ASC', 'id' => 'ASC'],
		);

		return $this->json(['items' => array_map(static fn (ContentHealthReviewPolicy $p): array => $p->toArray(), $policies)]);
	}

	#[Route('/policies', name: 'api_admin_content_health_policies_create', methods: ['POST'])]
	public function createPolicy(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$name = trim((string) ($data['name'] ?? ''));
		if ('' === $name) {
			return $this->json(['error' => 'Policy name is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$assigneeUserId = isset($data['assigneeUserId']) && is_numeric($data['assigneeUserId']) ? (int) $data['assigneeUserId'] : null;
		if (null !== $assigneeUserId) {
			$assignee = $this->entityManager->find(User::class, $assigneeUserId);
			if (!$assignee instanceof User || [] === $assignee->getRegistrationRoles($siteId)) {
				return $this->json(['error' => 'Assignee user is not registered on this site.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
		}

		$rawRole = is_string($data['assigneeRoleKey'] ?? null) ? strtoupper(trim($data['assigneeRoleKey'])) : 'ROLE_EDITOR';
		if ('' !== $rawRole && 1 !== preg_match('/^[A-Z][A-Z0-9_]{1,127}$/', $rawRole)) {
			return $this->json(['error' => 'Invalid assigneeRoleKey format.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$policy = new ContentHealthReviewPolicy($siteId, $name, (int) ($data['cadenceDays'] ?? 90));
		$policy->setContentType(substr((string) ($data['contentType'] ?? '*'), 0, 64))->
			setPathPrefix(is_string($data['pathPrefix'] ?? null) ? $data['pathPrefix'] : null)->
			setAssigneeType((string) ($data['assigneeType'] ?? ContentHealthReviewPolicy::ASSIGNEE_ROLE))->
			setAssigneeRoleKey('' !== $rawRole ? $rawRole : 'ROLE_EDITOR')->
			setAssigneeUserId($assigneeUserId)->
			setPriority((int) ($data['priority'] ?? 100))->
			setEnabled((bool) ($data['enabled'] ?? true));

		$this->entityManager->persist($policy);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'health_policy_update',
			summary: sprintf('Created content review policy "%s" (%d days)', $policy->getName(), $policy->getCadenceDays()),
			objectType: 'ContentHealthReviewPolicy',
			objectId: $policy->getId(),
			siteId: $siteId,
		);

		return $this->json($policy->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/policies/{id}', name: 'api_admin_content_health_policies_delete', methods: ['DELETE'])]
	public function deletePolicy(Request $request, int $id): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$policy = $this->entityManager->find(ContentHealthReviewPolicy::class, $id);
		if (!$policy instanceof ContentHealthReviewPolicy || $policy->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$name = $policy->getName();
		$this->entityManager->remove($policy);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'health_policy_update',
			summary: sprintf('Deleted content review policy "%s" (#%d)', $name, $id),
			objectType: 'ContentHealthReviewPolicy',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['ok' => true]);
	}

	#[Route('/staleness', name: 'api_admin_content_health_staleness_list', methods: ['GET'])]
	public function listStaleness(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$states = $this->entityManager->getRepository(ContentHealthReviewState::class)->findBy(
			['siteId' => (int) $site->getId()],
			['nextReviewDueAt' => 'ASC'],
			200,
		);

		return $this->json(['items' => array_map(static fn (ContentHealthReviewState $s): array => $s->toArray(), $states)]);
	}

	#[Route('/staleness/evaluate', name: 'api_admin_content_health_staleness_evaluate', methods: ['POST'])]
	public function evaluateStaleness(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$data = json_decode($request->getContent(), true);
		$dryRun = is_array($data) && (bool) ($data['dryRun'] ?? false);

		return $this->json($this->stalenessEvaluator->evaluateSite((int) $site->getId(), $dryRun));
	}

	#[Route('/not-found', name: 'api_admin_content_health_not_found_list', methods: ['GET'])]
	public function listNotFound(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$status = $request->query->getString('status', ContentHealthNotFoundIssue::STATUS_OPEN);
		$criteria = ['siteId' => (int) $site->getId()];
		if ('all' !== $status) {
			$criteria['status'] = $status;
		}
		$items = $this->entityManager->getRepository(ContentHealthNotFoundIssue::class)->findBy($criteria, ['lastSeenAt' => 'DESC'], 200);

		return $this->json(['items' => array_map(static fn (ContentHealthNotFoundIssue $i): array => $i->toArray(), $items)]);
	}

	#[Route('/not-found/{id}/{action}', name: 'api_admin_content_health_not_found_action', requirements: ['action' => 'ignore|reopen|resolve'], methods: ['POST'])]
	public function notFoundAction(Request $request, int $id, string $action): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$issue = $this->entityManager->find(ContentHealthNotFoundIssue::class, $id);
		if (!$issue instanceof ContentHealthNotFoundIssue || $issue->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if ('ignore' === $action) {
			$issue->setStatus(ContentHealthNotFoundIssue::STATUS_IGNORED);
		} elseif ('resolve' === $action) {
			$issue->setStatus(ContentHealthNotFoundIssue::STATUS_RESOLVED)->setResolvedAt($now);
		} else {
			$issue->setStatus(ContentHealthNotFoundIssue::STATUS_OPEN)->setResolvedAt(null);
		}
		$this->entityManager->flush();

		if ('ignore' === $action) {
			$this->audit->record(
				action: 'health_404_ignore',
				summary: sprintf('Ignored visitor 404 issue #%d (%s)', $id, $issue->getPath()),
				objectType: 'ContentHealthNotFoundIssue',
				objectId: $id,
				siteId: $siteId,
			);
		} else {
			$this->audit->record(
				action: 'health_404_resolve',
				summary: sprintf('%s visitor 404 issue #%d (%s)', ucfirst($action), $id, $issue->getPath()),
				objectType: 'ContentHealthNotFoundIssue',
				objectId: $id,
				siteId: $siteId,
			);
		}

		return $this->json($issue->toArray());
	}

	#[Route('/not-found', name: 'api_admin_content_health_not_found_clear', methods: ['DELETE'])]
	public function clearNotFound(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$status = $request->query->getString('status', '');
		$deleted = $this->notFoundMonitor->clearForSite((int) $site->getId(), '' !== $status ? $status : null);

		return $this->json(['deleted' => $deleted]);
	}

	#[Route('/wcag/analyze', name: 'api_admin_content_health_wcag_analyze', methods: ['POST'])]
	public function analyzeWcag(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$data = json_decode($request->getContent(), true);
		$tree = is_array($data) && is_array($data['tree'] ?? null) ? $data['tree'] : [];
		$violations = $this->wcagAnalyzer->analyze($tree, 1, (int) $site->getId());

		return $this->json([
			'violations' => array_map(static fn ($v): array => $v->toArray(), $violations),
		]);
	}

	/**
	 * @param list<string> $allowedRoles
	 *
	 * @return array{0: ?Site, 1: ?JsonResponse}
	 */
	private function resolveAuthorizedSite(Request $request, array $allowedRoles): array
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return [null, $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED)];
		}

		$site = null;
		$siteIdParam = $request->query->get('siteId');
		if (null !== $siteIdParam && '' !== $siteIdParam) {
			$validated = filter_var($siteIdParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (false === $validated) {
				return [null, $this->json(['error' => 'Invalid siteId.'], Response::HTTP_BAD_REQUEST)];
			}
			$found = $this->sites->find($validated, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($found instanceof Site) {
				$site = $found;
			}
		} elseif (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$site = SiteRegistry::getCurrent();
		}

		if (!$site instanceof Site) {
			return [null, $this->json(['error' => 'Site not found.'], Response::HTTP_NOT_FOUND)];
		}

		if (!$this->siteAccessPolicy->canManageSite($user, $site, $allowedRoles)) {
			return [null, $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN)];
		}

		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return [null, $this->json(['error' => 'Content Health plugin is not active for this site.'], Response::HTTP_NOT_FOUND)];
		}

		return [$site, null];
	}
}
