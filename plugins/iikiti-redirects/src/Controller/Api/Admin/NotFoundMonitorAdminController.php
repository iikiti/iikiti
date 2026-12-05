<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Redirects\Entity\RedirectNotFoundLog;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Service\NotFoundMonitorService;
use iikiti\Extension\Redirects\Service\RedirectSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(RedirectSettings::PLUGIN_SLUG)]
#[IsGranted('ROLE_EDITOR')]
final class NotFoundMonitorAdminController extends AbstractController
{
	public function __construct(
		private readonly NotFoundMonitorService $monitor,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('/api/admin/plugins/iikiti-redirects/not-found', name: 'api_admin_plugin_redirects_not_found_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$search = $request->query->getString('search');
		$result = $this->monitor->list((int) $site->getId(), [
			'status' => $request->query->getString('status', 'open'),
			'sort' => $request->query->getString('sort', 'hits'),
			'search' => '' !== $search ? $search : null,
			'page' => max(1, $request->query->getInt('page', 1)),
			'limit' => min(200, max(1, $request->query->getInt('limit', 50))),
		]);

		return $this->json([
			'items' => array_map(static fn (RedirectNotFoundLog $l): array => $l->toArray(), $result['items']),
			'total' => $result['total'],
			'page' => $result['page'],
			'limit' => $result['limit'],
			'canBulkClear' => $this->isGranted('ROLE_SITE_MANAGER'),
		]);
	}

	#[Route('/api/admin/plugins/iikiti-redirects/not-found/{id}/resolve', name: 'api_admin_plugin_redirects_not_found_resolve', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function resolve(int $id, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$log = $this->monitor->findForSite((int) $site->getId(), $id);
		if (!$log instanceof RedirectNotFoundLog) {
			return $this->json(['error' => '404 log entry not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$actionType = is_string($payload['actionType'] ?? null) ? strtolower(trim($payload['actionType'])) : RedirectRule::ACTION_REDIRECT;
		if (RedirectRule::ACTION_CONTROLLER === $actionType && !$this->isGranted('ROLE_SITE_MANAGER')) {
			return $this->json(['error' => 'Creating controller target rules requires ROLE_SITE_MANAGER.'], Response::HTTP_FORBIDDEN);
		}

		$matchType = is_string($payload['matchType'] ?? null) ? strtolower(trim($payload['matchType'])) : RedirectRule::MATCH_EXACT;
		if (RedirectRule::MATCH_REGEX === $matchType && !$this->isGranted('ROLE_SITE_MANAGER')) {
			return $this->json(['error' => 'Creating regex redirects requires ROLE_SITE_MANAGER.'], Response::HTTP_FORBIDDEN);
		}

		$user = $this->getUser();
		$rawActorId = $user instanceof User ? $user->getId() : null;
		$actorId = is_numeric($rawActorId) ? (int) $rawActorId : null;

		try {
			$resolved = $this->monitor->resolve($site, $log, $payload, $actorId);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->json([
			'log' => $resolved['log']->toArray(),
			'rule' => $resolved['rule']->toArray(),
			'warnings' => $resolved['warnings'],
		], Response::HTTP_CREATED);
	}

	#[Route('/api/admin/plugins/iikiti-redirects/not-found/{id}', name: 'api_admin_plugin_redirects_not_found_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$log = $this->monitor->findForSite((int) $site->getId(), $id);
		if (!$log instanceof RedirectNotFoundLog) {
			return $this->json(['error' => '404 log entry not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !array_key_exists('ignored', $payload)) {
			return $this->json(['error' => 'Boolean "ignored" field is required.'], Response::HTTP_BAD_REQUEST);
		}

		$ignored = (bool) $payload['ignored'];
		$updated = $this->monitor->setIgnored($log, $ignored);
		$this->auditRecorder?->record(
			summary: sprintf('%s 404 monitor log #%d (%s)', $ignored ? 'Ignored' : 'Unignored', $id, $updated->getPath()),
			action: 'not_found_ignored',
			objectType: 'redirect_not_found_logs',
			objectId: $id,
			afterState: ['ignored' => $ignored],
			siteId: (int) $site->getId(),
		);

		return $this->json($updated->toArray());
	}

	#[Route('/api/admin/plugins/iikiti-redirects/not-found/{id}', name: 'api_admin_plugin_redirects_not_found_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$log = $this->monitor->findForSite((int) $site->getId(), $id);
		if (!$log instanceof RedirectNotFoundLog) {
			return $this->json(['error' => '404 log entry not found.'], Response::HTTP_NOT_FOUND);
		}

		$path = $log->getPath();
		$this->monitor->delete($log);
		$this->auditRecorder?->record(
			summary: sprintf('Deleted 404 monitor log #%d (%s)', $id, $path),
			action: 'not_found_deleted',
			objectType: 'redirect_not_found_logs',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return $this->json(['deleted' => true]);
	}

	#[Route('/api/admin/plugins/iikiti-redirects/not-found', name: 'api_admin_plugin_redirects_not_found_clear', methods: ['DELETE'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function clear(Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$rawStatus = $request->query->getString('status');
		$status = '' !== $rawStatus ? $rawStatus : null;
		$olderThanDays = $request->query->has('olderThanDays') && '' !== $request->query->getString('olderThanDays') ?
			$request->query->getInt('olderThanDays') :
			null;

		try {
			$deleted = $this->monitor->clear((int) $site->getId(), $status, $olderThanDays);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return $this->json(['deleted' => $deleted]);
	}

	private function resolveAuthorizedSite(): ?Site
	{
		$user = $this->getUser();
		if (!$user instanceof User || !SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return null;
		}
		$site = SiteRegistry::getCurrent();
		if (!$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_EDITOR'])) {
			return null;
		}

		return $site;
	}
}
