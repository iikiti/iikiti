<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeOverride;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin API for configuring the 3-tier Block Editor editing mode hierarchy:
 * Application default -> Site override -> Target (Template / Page / ReusableBlock) override.
 */
#[AsController]
final readonly class EditingModeAdminController
{
	private const array ALLOWED_TARGET_TYPES = ['template', 'object', 'page', 'reusable_block'];

	public function __construct(
		private Security $security,
		private ApplicationRepository $applications,
		private SiteRepository $sites,
		private EntityManagerInterface $entityManager,
		private EditingModeResolver $resolver,
		private PermissionChecker $permissionChecker,
		private SiteAccessPolicy $siteAccessPolicy,
		private RevisionTargetRegistry $targets,
		private MfaAuthenticationGate $mfaGate,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('/api/admin/applications/{applicationId}/editor-mode', name: 'api_admin_application_editor_mode_get', requirements: ['applicationId' => '\d+'], methods: ['GET'])]
	public function getApplicationMode(int $applicationId): JsonResponse
	{
		$user = $this->authenticatedUser();
		if (!$user instanceof User) {
			return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$application = $this->applications->find($applicationId);
		if (!$application instanceof Application) {
			return new JsonResponse(['error' => 'Application not found'], Response::HTTP_NOT_FOUND);
		}

		$mode = $this->resolver->resolveForApplication($application);

		return new JsonResponse([
			'scope' => 'application',
			'applicationId' => (int) $application->getId(),
			'editingMode' => $mode->value,
			'effectiveMode' => $mode->value,
		]);
	}

	#[Route('/api/admin/applications/{applicationId}/editor-mode', name: 'api_admin_application_editor_mode_put', requirements: ['applicationId' => '\d+'], methods: ['PUT'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function putApplicationMode(int $applicationId, Request $request): JsonResponse
	{
		$user = $this->authenticatedUser();
		if (!$user instanceof User) {
			return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$application = $this->applications->find($applicationId);
		if (!$application instanceof Application) {
			return new JsonResponse(['error' => 'Application not found'], Response::HTTP_NOT_FOUND);
		}

		$data = $this->decodePayload($request);
		$mode = EditingMode::tryFromNullable($data['editingMode'] ?? null);
		if (null === $mode) {
			return new JsonResponse(['error' => 'Invalid editingMode. Allowed values: collaborative, exclusive.'], Response::HTTP_BAD_REQUEST);
		}

		$config = $application->getConfiguration();
		$config->set(EditingModeResolver::CONFIG_KEY, $mode->value);
		$application->setConfiguration($config);
		$this->entityManager->persist($application);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated application #%d block editor mode to %s', $applicationId, $mode->value),
			action: 'updated_configuration',
			objectType: 'Application',
			objectId: $applicationId,
			details: ['editingMode' => $mode->value],
		);

		return new JsonResponse([
			'scope' => 'application',
			'applicationId' => (int) $application->getId(),
			'editingMode' => $mode->value,
			'effectiveMode' => $mode->value,
		]);
	}

	#[Route('/api/site/{siteId}/editor-mode', name: 'api_site_editor_mode_get', requirements: ['siteId' => '\d+'], methods: ['GET'])]
	public function getSiteMode(int $siteId): JsonResponse
	{
		$user = $this->authenticatedUser();
		if (!$user instanceof User) {
			return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		$site = $this->sites->find($siteId);
		if (!$site instanceof Site) {
			return $this->siteAccessPolicy->isGlobalAdmin($user)
				? new JsonResponse(['error' => 'Site not found'], Response::HTTP_NOT_FOUND)
				: new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		if (!$this->canManageSite($user, $site)) {
			return new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$resolved = $this->resolver->resolveForSite($site);

		return new JsonResponse([
			'scope' => 'site',
			'siteId' => (int) $site->getId(),
			'editingMode' => $resolved->siteSetting->value,
		] + $resolved->toArray());
	}

	#[Route('/api/site/{siteId}/editor-mode', name: 'api_site_editor_mode_put', requirements: ['siteId' => '\d+'], methods: ['PUT'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function putSiteMode(int $siteId, Request $request): JsonResponse
	{
		$user = $this->authenticatedUser();
		if (!$user instanceof User) {
			return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		$site = $this->sites->find($siteId);
		if (!$site instanceof Site) {
			return $this->siteAccessPolicy->isGlobalAdmin($user)
				? new JsonResponse(['error' => 'Site not found'], Response::HTTP_NOT_FOUND)
				: new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		if (!$this->canManageSite($user, $site)) {
			return new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$data = $this->decodePayload($request);
		$override = EditingModeOverride::tryFromNullable($data['editingMode'] ?? null);
		if (null === $override) {
			return new JsonResponse(['error' => 'Invalid editingMode. Allowed values: inherit, collaborative, exclusive.'], Response::HTTP_BAD_REQUEST);
		}

		$config = $site->getConfiguration();
		$config->set(EditingModeResolver::CONFIG_KEY, $override->value);
		$site->setConfiguration($config);
		$this->entityManager->persist($site);
		$this->entityManager->flush();

		$resolved = $this->resolver->resolveForSite($site);

		$this->auditRecorder?->record(
			summary: sprintf('Updated site #%d block editor mode to %s', $siteId, $override->value),
			action: 'updated_configuration',
			objectType: 'Site',
			objectId: $siteId,
			details: ['editingMode' => $override->value, 'effectiveMode' => $resolved->effectiveMode->value],
		);

		return new JsonResponse([
			'scope' => 'site',
			'siteId' => (int) $site->getId(),
			'editingMode' => $resolved->siteSetting->value,
		] + $resolved->toArray());
	}

	#[Route('/api/admin/editor-mode/{contextType}/{contextId}', name: 'api_admin_target_editor_mode_get', requirements: ['contextId' => '\d+'], methods: ['GET'])]
	public function getTargetMode(string $contextType, int $contextId): JsonResponse
	{
		$user = $this->authenticatedUser();
		if (!$user instanceof User) {
			return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (!in_array($contextType, self::ALLOWED_TARGET_TYPES, true) || $contextId <= 0) {
			return new JsonResponse(['error' => 'Invalid target context'], Response::HTTP_BAD_REQUEST);
		}
		$normalizedType = 'page' === $contextType ? 'object' : $contextType;
		$provider = $this->targets->get($normalizedType);
		$target = $provider?->load($contextId);
		if (null === $provider || null === $target) {
			return new JsonResponse(['error' => 'Target not found'], Response::HTTP_NOT_FOUND);
		}
		$targetSiteId = (int) $target->getSiteId();
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if ($targetSiteId > 0 && $currentSiteId > 0 && $targetSiteId !== $currentSiteId && !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return new JsonResponse(['error' => 'Target not found'], Response::HTTP_NOT_FOUND);
		}
		$policy = new ContentAccessPolicy($this->permissionChecker, $this->siteAccessPolicy);
		if (!$policy->canAccessTarget($user, $normalizedType, 'write', $target)) {
			return new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$resolved = $this->resolver->resolveForTarget($target);

		return new JsonResponse([
			'scope' => 'target',
			'contextType' => $normalizedType,
			'contextId' => $contextId,
			'editingMode' => $resolved->targetSetting->value,
		] + $resolved->toArray());
	}

	#[Route('/api/admin/editor-mode/{contextType}/{contextId}', name: 'api_admin_target_editor_mode_put', requirements: ['contextId' => '\d+'], methods: ['PUT'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function putTargetMode(string $contextType, int $contextId, Request $request): JsonResponse
	{
		$user = $this->authenticatedUser();
		if (!$user instanceof User) {
			return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (!in_array($contextType, self::ALLOWED_TARGET_TYPES, true) || $contextId <= 0) {
			return new JsonResponse(['error' => 'Invalid target context'], Response::HTTP_BAD_REQUEST);
		}
		$normalizedType = 'page' === $contextType ? 'object' : $contextType;
		$provider = $this->targets->get($normalizedType);
		$target = $provider?->load($contextId);
		if (null === $provider || null === $target) {
			return new JsonResponse(['error' => 'Target not found'], Response::HTTP_NOT_FOUND);
		}
		$targetSiteId = (int) $target->getSiteId();
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if ($targetSiteId > 0 && $currentSiteId > 0 && $targetSiteId !== $currentSiteId && !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return new JsonResponse(['error' => 'Target not found'], Response::HTTP_NOT_FOUND);
		}
		$lockPolicy = new EditorLockAccessPolicy($this->permissionChecker, $this->siteAccessPolicy);
		if (!$lockPolicy->canForceTakeover($user, $normalizedType, $target)) {
			return new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$data = $this->decodePayload($request);
		$override = EditingModeOverride::tryFromNullable($data['editingMode'] ?? null);
		if (null === $override) {
			return new JsonResponse(['error' => 'Invalid editingMode. Allowed values: inherit, collaborative, exclusive.'], Response::HTTP_BAD_REQUEST);
		}

		$target->setProperty(EditingModeResolver::TARGET_PROPERTY_KEY, $override->value);
		$this->entityManager->persist($target);
		$this->entityManager->flush();

		$resolved = $this->resolver->resolveForTarget($target);

		$this->auditRecorder?->record(
			summary: sprintf('Updated %s #%d block editor mode to %s', $normalizedType, $contextId, $override->value),
			action: 'updated_configuration',
			objectType: ucfirst($normalizedType),
			objectId: $contextId,
			details: ['editingMode' => $override->value, 'effectiveMode' => $resolved->effectiveMode->value],
		);

		return new JsonResponse([
			'scope' => 'target',
			'contextType' => $normalizedType,
			'contextId' => $contextId,
			'editingMode' => $resolved->targetSetting->value,
		] + $resolved->toArray());
	}

	private function authenticatedUser(): ?User
	{
		$user = $this->security->getUser();
		if ($user instanceof User && $this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $user;
		}

		return null;
	}

	private function canManageSite(User $user, Site $site): bool
	{
		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$siteId = (int) ($site->getId() ?? 0);
		if ($currentSiteId > 0 && $siteId > 0 && $currentSiteId !== $siteId) {
			return false;
		}

		return $this->siteAccessPolicy->canManageSite($user, $site);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodePayload(Request $request): array
	{
		$raw = $request->getContent();
		if ('' === trim($raw)) {
			return [];
		}
		$decoded = json_decode($raw, true);

		return is_array($decoded) ? $decoded : [];
	}
}
