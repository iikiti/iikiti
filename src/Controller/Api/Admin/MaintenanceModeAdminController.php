<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Maintenance\Mode\MaintenancePolicy;
use iikiti\CMS\Maintenance\Mode\MaintenanceStateStore;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/admin/ops/maintenance')]
final readonly class MaintenanceModeAdminController
{
	public function __construct(
		private MaintenanceStateStore $store,
		private SiteRepository $sites,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
		private SudoModeGuard $sudoModeGuard,
		private ?AuditRecorder $auditRecorder = null,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
	) {
	}

	#[Route('', name: 'api_admin_ops_maintenance_get', methods: ['GET'])]
	public function get(): JsonResponse
	{
		$user = $this->security->getUser();
		$isGlobalAdmin = $user instanceof User && $this->siteAccessPolicy->isGlobalAdmin($user);

		$sitePolicies = [];
		foreach ($this->sites->findAllWithProperties() as $site) {
			if (!$isGlobalAdmin && (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER']))) {
				continue;
			}
			$sitePolicies[] = [
				'siteId' => $site->getId(),
				'name' => (string) ($site->getProperties()->get('name')?->getValue() ?? ''),
				'domain' => (string) ($site->getProperties()->get('domain')?->getValue() ?? ''),
				'policy' => $this->store->getSitePolicy($site)->toArray(),
			];
		}

		return new JsonResponse([
			'canManageGlobal' => $isGlobalAdmin,
			'global' => $isGlobalAdmin ? $this->store->getGlobalPolicy()->toArray() : null,
			'sites' => $sitePolicies,
		]);
	}

	#[Route('/global', name: 'api_admin_ops_maintenance_global_put', methods: ['PUT'])]
	public function updateGlobal(Request $request): JsonResponse
	{
		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException('Only global administrators may manage global maintenance mode.');
		}

		$this->sudoModeGuard->requireRecentAuthentication();
		$payload = $this->decodeJsonBody($request);

		try {
			$after = MaintenancePolicy::fromInput($payload, 'prod' === $this->environment);
		} catch (\InvalidArgumentException $exception) {
			throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
		}

		$before = $this->store->getGlobalPolicy();
		$application = $this->store->saveGlobalPolicy($after);

		$this->auditRecorder?->record(
			sprintf('Updated global maintenance mode to %s', $after->mode->value),
			'maintenance_mode_updated',
			'application',
			$application->getId(),
			beforeState: $before->toArray(),
			afterState: $after->toArray(),
			siteId: 0,
		);

		return new JsonResponse([
			'scope' => 'global',
			'policy' => $after->toArray(),
		]);
	}

	#[Route('/sites/{siteId}', name: 'api_admin_ops_maintenance_site_put', requirements: ['siteId' => '\d+'], methods: ['PUT'])]
	public function updateSite(int $siteId, Request $request): JsonResponse
	{
		$site = $this->sites->find($siteId);
		if (!$site instanceof Site) {
			throw new NotFoundHttpException(sprintf('Site #%d not found.', $siteId));
		}

		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER'])) {
			throw new AccessDeniedHttpException('You are not authorized to manage maintenance mode for this site.');
		}

		$this->sudoModeGuard->requireRecentAuthentication();
		$payload = $this->decodeJsonBody($request);

		try {
			$after = MaintenancePolicy::fromInput($payload, 'prod' === $this->environment);
		} catch (\InvalidArgumentException $exception) {
			throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
		}

		$before = $this->store->getSitePolicy($site);
		$this->store->saveSitePolicy($site, $after);

		$siteDomain = (string) ($site->getProperties()->get('domain')?->getValue() ?? '#'.$siteId);
		$this->auditRecorder?->record(
			sprintf('Updated maintenance mode for site #%d (%s) to %s', $siteId, $siteDomain, $after->mode->value),
			'maintenance_mode_updated',
			'site',
			$site->getId(),
			beforeState: $before->toArray(),
			afterState: $after->toArray(),
			siteId: null !== $site->getId() ? (int) $site->getId() : null,
		);

		return new JsonResponse([
			'scope' => 'site',
			'siteId' => $site->getId(),
			'policy' => $after->toArray(),
		]);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function decodeJsonBody(Request $request): array
	{
		try {
			$decoded = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new BadRequestHttpException('Invalid JSON payload.', $exception);
		}
		if (!\is_array($decoded)) {
			throw new BadRequestHttpException('Expected JSON object.');
		}

		/** @var array<string,mixed> $decoded */
		return $decoded;
	}
}
