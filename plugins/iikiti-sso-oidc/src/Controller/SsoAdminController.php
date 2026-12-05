<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Manager\UserRoleManager;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Repository\SsoProviderRepository;
use iikiti\Extension\SsoOidc\Repository\SsoUserIdentityRepository;
use iikiti\Extension\SsoOidc\Service\OidcClientService;
use iikiti\Extension\SsoOidc\Service\SsoSecretStore;
use iikiti\Extension\SsoOidc\SsoOidcBundle;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SITE_MANAGER')]
final readonly class SsoAdminController
{
	/** @var list<string> */
	private const array SITE_MANAGE_ROLES = ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	public function __construct(
		private SsoProviderRepository $providers,
		private SsoUserIdentityRepository $identities,
		private SiteRepository $sites,
		private EntityManagerInterface $entityManager,
		private SsoSecretStore $secrets,
		private OidcClientService $oidc,
		private SiteAccessPolicy $siteAccessPolicy,
		private RoleHierarchyInterface $roleHierarchy,
		private SudoModeGuard $sudoMode,
		private Security $security,
		private ?PluginActivationChecker $activationChecker = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?\iikiti\CMS\Repository\Object\UserGroupRepository $userGroups = null,
		private ?\iikiti\CMS\Security\UserGroupMembershipService $memberships = null,
		private ?\iikiti\Extension\SsoOidc\Service\SsoGroupSynchronizer $groupSync = null,
	) {
	}

	#[Route('/api/admin/sso/providers', name: 'api_admin_sso_providers_list', methods: ['GET'])]
	public function listProviders(): JsonResponse
	{
		$this->assertPluginActive();
		$actor = $this->requireActor();

		if ($this->siteAccessPolicy->isGlobalAdmin($actor)) {
			$list = $this->providers->findBy([], ['siteId' => 'ASC', 'priority' => 'ASC']);
		} else {
			$manageableIds = array_map('intval', $this->siteAccessPolicy->getManageableSiteIds($actor, self::SITE_MANAGE_ROLES));
			$list = [] === $manageableIds ?
				[] :
				$this->providers->findBy(['siteId' => $manageableIds], ['siteId' => 'ASC', 'priority' => 'ASC']);
		}

		return new JsonResponse([
			'providers' => array_map(
				fn (SsoProvider $p): array => $p->toAdminArray(
					$this->secrets->hasClientSecret($p),
					$this->secrets->hasSpPrivateKey($p),
				),
				$list,
			),
		]);
	}

	#[Route('/api/admin/sso/providers', name: 'api_admin_sso_providers_create', methods: ['POST'])]
	public function createProvider(Request $request): JsonResponse
	{
		$this->assertPluginActive();
		$this->sudoMode->requireRecentAuthentication();
		$actor = $this->requireActor();
		$data = $this->decodeJson($request);

		$siteId = \is_int($data['siteId'] ?? null) ? max(0, $data['siteId']) : 0;
		$this->assertCanManageSiteId($actor, $siteId);

		try {
			$provider = new SsoProvider(
				siteId: $siteId,
				slug: (string) ($data['slug'] ?? ''),
				name: (string) ($data['name'] ?? ''),
				protocol: (string) ($data['protocol'] ?? SsoProvider::PROTOCOL_OIDC),
			);
			$this->applyMutableFields($actor, $provider, $data);

			$this->entityManager->wrapInTransaction(function () use ($provider, $data): void {
				$this->entityManager->persist($provider);
				$this->entityManager->flush();
				$this->applySecrets($provider, $data);
			});
		} catch (UniqueConstraintViolationException) {
			return new JsonResponse(['error' => 'An SSO provider with this slug already exists for this site.'], Response::HTTP_CONFLICT);
		} catch (\InvalidArgumentException $exception) {
			return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		$this->auditRecorder?->record(
			sprintf('Created SSO provider "%s"', $provider->getSlug()),
			'sso_provider_created',
			'sso_provider',
			$provider->getId(),
			details: [
				'site_id' => $provider->getSiteId(),
				'slug' => $provider->getSlug(),
				'protocol' => $provider->getProtocol(),
			],
			siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
		);

		return new JsonResponse([
			'provider' => $provider->toAdminArray(
				$this->secrets->hasClientSecret($provider),
				$this->secrets->hasSpPrivateKey($provider),
			),
		], Response::HTTP_CREATED);
	}

	#[Route('/api/admin/sso/providers/{id<\d+>}', name: 'api_admin_sso_providers_update', methods: ['PATCH'])]
	public function updateProvider(int $id, Request $request): JsonResponse
	{
		$this->assertPluginActive();
		$this->sudoMode->requireRecentAuthentication();
		$actor = $this->requireActor();
		$provider = $this->providers->find($id);
		if (null === $provider) {
			return new JsonResponse(['error' => 'SSO provider not found.'], Response::HTTP_NOT_FOUND);
		}
		$this->assertCanManageSiteId($actor, $provider->getSiteId());

		$data = $this->decodeJson($request);
		try {
			$this->applyMutableFields($actor, $provider, $data);
			$provider->touch();
			$this->entityManager->wrapInTransaction(function () use ($provider, $data): void {
				$this->entityManager->flush();
				$this->applySecrets($provider, $data);
			});
		} catch (\InvalidArgumentException $exception) {
			return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		$this->auditRecorder?->record(
			sprintf('Updated SSO provider "%s"', $provider->getSlug()),
			'sso_provider_updated',
			'sso_provider',
			$provider->getId(),
			siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
		);

		return new JsonResponse([
			'provider' => $provider->toAdminArray(
				$this->secrets->hasClientSecret($provider),
				$this->secrets->hasSpPrivateKey($provider),
			),
		]);
	}

	#[Route('/api/admin/sso/providers/{id<\d+>}', name: 'api_admin_sso_providers_delete', methods: ['DELETE'])]
	public function deleteProvider(int $id): JsonResponse
	{
		$this->assertPluginActive();
		$this->sudoMode->requireRecentAuthentication();
		$actor = $this->requireActor();
		$provider = $this->providers->find($id);
		if (null === $provider) {
			return new JsonResponse(['error' => 'SSO provider not found.'], Response::HTTP_NOT_FOUND);
		}
		$this->assertCanManageSiteId($actor, $provider->getSiteId());

		$this->secrets->deleteAllSecrets($provider);
		$this->memberships?->removeAllForProvider($id);
		$this->entityManager->remove($provider);
		$this->entityManager->flush();
		$this->auditRecorder?->record(
			sprintf('Deleted SSO provider "%s"', $provider->getSlug()),
			'sso_provider_deleted',
			'sso_provider',
			$id,
			siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
		);

		return new JsonResponse(null, Response::HTTP_NO_CONTENT);
	}

	#[Route('/api/admin/sso/providers/{id<\d+>}/test-discovery', name: 'api_admin_sso_providers_test_discovery', methods: ['POST'])]
	public function testDiscovery(int $id): JsonResponse
	{
		$this->assertPluginActive();
		$actor = $this->requireActor();
		$provider = $this->providers->find($id);
		if (null === $provider || SsoProvider::PROTOCOL_OIDC !== $provider->getProtocol()) {
			return new JsonResponse(['error' => 'OIDC provider not found.'], Response::HTTP_NOT_FOUND);
		}
		$this->assertCanManageSiteId($actor, $provider->getSiteId());

		try {
			$doc = $this->oidc->discover($provider, true);

			return new JsonResponse([
				'ok' => true,
				'issuer' => $doc['issuer'] ?? null,
				'authorizationEndpoint' => $doc['authorization_endpoint'] ?? null,
				'tokenEndpoint' => $doc['token_endpoint'] ?? null,
				'jwksUri' => $doc['jwks_uri'] ?? null,
			]);
		} catch (\Throwable $exception) {
			return new JsonResponse(['ok' => false, 'error' => $exception->getMessage()], Response::HTTP_BAD_GATEWAY);
		}
	}

	#[Route('/api/admin/sso/providers/{id<\d+>}/identities', name: 'api_admin_sso_providers_identities', methods: ['GET'])]
	public function listIdentities(int $id): JsonResponse
	{
		$this->assertPluginActive();
		$actor = $this->requireActor();
		$provider = $this->providers->find($id);
		if (null === $provider) {
			return new JsonResponse(['error' => 'SSO provider not found.'], Response::HTTP_NOT_FOUND);
		}
		$this->assertCanManageSiteId($actor, $provider->getSiteId());

		return new JsonResponse([
			'identities' => array_map(
				static fn ($identity): array => $identity->toSummaryArray(),
				$this->identities->findByProviderId($id),
			),
		]);
	}

	#[Route('/api/admin/sso/identities/{id<\d+>}', name: 'api_admin_sso_identities_delete', methods: ['DELETE'])]
	public function unlinkIdentity(int $id): JsonResponse
	{
		$this->assertPluginActive();
		$this->sudoMode->requireRecentAuthentication();
		$actor = $this->requireActor();
		$identity = $this->identities->find($id);
		if (null === $identity) {
			return new JsonResponse(['error' => 'SSO identity not found.'], Response::HTTP_NOT_FOUND);
		}
		$provider = $this->providers->find($identity->getProviderId());
		if (null === $provider) {
			return new JsonResponse(['error' => 'SSO provider not found.'], Response::HTTP_NOT_FOUND);
		}
		$this->assertCanManageSiteId($actor, $provider->getSiteId());

		$this->entityManager->remove($identity);
		$this->entityManager->flush();
		$this->auditRecorder?->record(
			'Unlinked SSO user identity',
			'sso_identity_unlinked',
			'sso_user_identity',
			$id,
			details: [
				'provider_id' => $identity->getProviderId(),
				'user_id' => $identity->getUserId(),
			],
			siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
		);

		return new JsonResponse(null, Response::HTTP_NO_CONTENT);
	}

	private function assertPluginActive(): void
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(SsoOidcBundle::PLUGIN_SLUG)) {
			throw new NotFoundHttpException('SSO plugin is not active.');
		}
	}

	private function requireActor(): User
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authenticated administrator required.');
		}

		return $user;
	}

	private function assertCanManageSiteId(User $actor, int $siteId): void
	{
		if (0 === $siteId) {
			if (!$this->siteAccessPolicy->isGlobalAdmin($actor)) {
				throw new AccessDeniedHttpException('Global administrator privileges required for global SSO providers.');
			}

			return;
		}

		$site = $this->sites->find($siteId);
		if (!$site instanceof Site) {
			throw new NotFoundHttpException('Target site not found.');
		}
		if (!$this->siteAccessPolicy->canManageSite($actor, $site, self::SITE_MANAGE_ROLES)) {
			throw new AccessDeniedHttpException('You do not have permission to manage SSO providers for this site.');
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function applyMutableFields(User $actor, SsoProvider $provider, array $data): void
	{
		$isGlobalAdmin = $this->siteAccessPolicy->isGlobalAdmin($actor);
		$actorReachableRoles = $this->resolveActorReachableRoles($actor, $provider->getSiteId());

		if (\is_string($data['name'] ?? null)) {
			$provider->setName($data['name']);
		}
		if (\is_bool($data['enabled'] ?? null)) {
			$provider->setEnabled($data['enabled']);
		}
		if (\is_int($data['priority'] ?? null)) {
			$provider->setPriority($data['priority']);
		}
		if (\array_key_exists('buttonLabel', $data)) {
			$provider->setButtonLabel(\is_string($data['buttonLabel']) ? $data['buttonLabel'] : null);
		}
		if (\is_array($data['config'] ?? null)) {
			$provider->setConfig($data['config']);
		}
		if (\is_bool($data['allowJitProvisioning'] ?? null)) {
			$provider->setAllowJitProvisioning($data['allowJitProvisioning']);
		}
		if (\is_bool($data['allowEmailAutoLink'] ?? null)) {
			if ($data['allowEmailAutoLink'] && !$isGlobalAdmin) {
				throw new \InvalidArgumentException('Only global administrators may enable automatic email account linking.');
			}
			$provider->setAllowEmailAutoLink($data['allowEmailAutoLink']);
		}
		if (\is_bool($data['requireVerifiedEmail'] ?? null)) {
			$provider->setRequireVerifiedEmail($data['requireVerifiedEmail']);
		}
		if (\is_string($data['mfaBypassMode'] ?? null)) {
			if (SsoProvider::MFA_BYPASS_ALWAYS === $data['mfaBypassMode'] && !$isGlobalAdmin) {
				throw new \InvalidArgumentException('Only global administrators may enable unconditional local MFA bypass.');
			}
			$provider->setMfaBypassMode($data['mfaBypassMode']);
		}
		if (\is_array($data['trustedIdpMfaValues'] ?? null)) {
			$provider->setTrustedIdpMfaValues(array_values(array_filter($data['trustedIdpMfaValues'], 'is_string')));
		}
		if (\is_array($data['roleMappings'] ?? null)) {
			/** @var list<array{idpGroup: string, targetRole: string, scope?: string}> $mappings */
			$mappings = [];
			foreach ($data['roleMappings'] as $entry) {
				if (!\is_array($entry) || !\is_string($entry['idpGroup'] ?? null) || !\is_string($entry['targetRole'] ?? null)) {
					throw new \InvalidArgumentException('Each role mapping must specify string idpGroup and targetRole.');
				}
				if (!$isGlobalAdmin && !\in_array($entry['targetRole'], $actorReachableRoles, true)) {
					throw new \InvalidArgumentException(sprintf('Cannot map role "%s" exceeding your own permissions.', $entry['targetRole']));
				}
				$mappings[] = [
					'idpGroup' => $entry['idpGroup'],
					'targetRole' => $entry['targetRole'],
					'scope' => \is_string($entry['scope'] ?? null) ? $entry['scope'] : 'site',
				];
			}
			$provider->setRoleMappings($mappings);
		}
		if (\is_array($data['defaultRoles'] ?? null)) {
			$roles = array_values(array_filter($data['defaultRoles'], 'is_string'));
			foreach ($roles as $role) {
				if (!$isGlobalAdmin && !\in_array($role, $actorReachableRoles, true)) {
					throw new \InvalidArgumentException(sprintf('Cannot assign default role "%s" exceeding your own permissions.', $role));
				}
			}
			$provider->setDefaultRoles($roles);
		}
		if (\is_bool($data['allowPrivilegedRoleMapping'] ?? null) &&
			0 === $provider->getSiteId() &&
			$isGlobalAdmin) {
			$provider->setAllowPrivilegedRoleMapping($data['allowPrivilegedRoleMapping']);
		}
		if (\is_array($data['groupMappings'] ?? null)) {
			$groupMappings = [];
			foreach ($data['groupMappings'] as $entry) {
				if (!\is_array($entry) || !\is_string($entry['idpGroup'] ?? null) || !is_numeric($entry['targetGroupId'] ?? null)) {
					throw new \InvalidArgumentException('Each group mapping must specify string idpGroup and integer targetGroupId.');
				}
				$gid = (int) $entry['targetGroupId'];
				$this->assertGroupAllowedForProvider($provider, $gid);
				$groupMappings[] = [
					'idpGroup' => trim($entry['idpGroup']),
					'targetGroupId' => $gid,
				];
			}
			$provider->setGroupMappings($groupMappings);
		}
		if (\is_array($data['defaultGroupIds'] ?? null)) {
			$defaultGroupIds = [];
			foreach ($data['defaultGroupIds'] as $rawGid) {
				if (!is_numeric($rawGid) || (int) $rawGid <= 0) {
					throw new \InvalidArgumentException('Each defaultGroupIds entry must be a positive integer.');
				}
				$gid = (int) $rawGid;
				$this->assertGroupAllowedForProvider($provider, $gid);
				$defaultGroupIds[] = $gid;
			}
			$provider->setDefaultGroupIds($defaultGroupIds);
		}
	}

	private function assertGroupAllowedForProvider(SsoProvider $provider, int $groupId): void
	{
		if (null === $this->userGroups || null === $this->groupSync) {
			return;
		}
		$group = $this->userGroups->find($groupId, null, null, ['filterBySite' => false]);
		if (null === $group) {
			throw new \InvalidArgumentException(sprintf('User group #%d does not exist.', $groupId));
		}
		if (!$this->groupSync->isGroupAllowedForProvider($provider, $group)) {
			throw new \InvalidArgumentException(sprintf('User group #%d is not permitted for this SSO provider.', $groupId));
		}
	}

	/**
	 * @return list<string>
	 */
	private function resolveActorReachableRoles(User $actor, int $siteId): array
	{
		$enums = $siteId > 0 ? $actor->getRegistrationRoles($siteId) : $actor->getGlobalRoles();
		$strings = array_values(UserRoleManager::convertEnumsToStrings($enums));

		return $this->roleHierarchy->getReachableRoleNames($strings);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function applySecrets(SsoProvider $provider, array $data): void
	{
		if (\is_string($data['clientSecret'] ?? null) && '' !== $data['clientSecret']) {
			$this->secrets->setClientSecret($provider, $data['clientSecret']);
		}
		if (\is_string($data['spPrivateKey'] ?? null) && '' !== $data['spPrivateKey']) {
			$this->secrets->setSpPrivateKey($provider, $data['spPrivateKey']);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodeJson(Request $request): array
	{
		$content = $request->getContent();
		if ('' === trim($content)) {
			return [];
		}
		try {
			$decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

			return \is_array($decoded) ? $decoded : [];
		} catch (\JsonException) {
			return [];
		}
	}
}
