<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Security\ManagedRoleReconciler;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Repository\SsoProviderRepository;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Entity\ScimResource;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use iikiti\Extension\SsoScim\Repository\ScimResourceRepository;
use iikiti\Extension\SsoScim\Security\ScimTokenGenerator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Business logic for managing SCIM 2.0 provisioning clients, token rotation,
 * role-mapping validation (including A1 actor-reachable escalation checks),
 * and admin group mappings.
 */
class ScimClientAdminApi
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ScimClientRepository $clients,
		private readonly ScimResourceRepository $resources,
		private readonly ScimTokenGenerator $tokenGenerator,
		private readonly ManagedRoleReconciler $roleReconciler,
		private readonly RoleHierarchyInterface $roleHierarchy,
		private readonly SiteRepository $sites,
		private readonly UserGroupRepository $userGroups,
		private readonly UserGroupMembershipService $memberships,
		private readonly ?SsoProviderRepository $ssoProviders = null,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @return list<ScimClient>
	 */
	public function listClients(User $actor, ?int $siteId = null): array
	{
		if (null !== $siteId) {
			$this->assertActorCanManageScope($actor, $siteId);

			return $this->clients->findBySiteId($siteId);
		}

		/** @var list<ScimClient> $all */
		$all = $this->clients->findAll();

		return array_values(array_filter(
			$all,
			fn (ScimClient $c): bool => $this->canActorManageScope($actor, $c->getSiteId()),
		));
	}

	/**
	 * @return list<ScimResource>
	 */
	public function listResources(User $actor, ScimClient $client, ?string $type = null): array
	{
		$this->assertActorCanManageScope($actor, $client->getSiteId());
		$clientId = (int) $client->getId();

		if (\in_array($type, [ScimResource::TYPE_USER, ScimResource::TYPE_GROUP], true)) {
			return $this->resources->findByClientAndType($clientId, $type);
		}

		/** @var list<ScimResource> $items */
		$items = $this->resources->findBy(['clientId' => $clientId], ['id' => 'ASC']);

		return $items;
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array{client: ScimClient, plainToken: string}
	 */
	public function createClient(User $actor, array $payload): array
	{
		$siteId = isset($payload['siteId']) && is_numeric($payload['siteId']) ? (int) $payload['siteId'] : 0;
		$name = trim((string) ($payload['name'] ?? ''));
		if ('' === $name || strlen($name) > 120) {
			throw new BadRequestHttpException('Client name must be between 1 and 120 characters.');
		}

		$this->assertActorCanManageScope($actor, $siteId);

		$tokenData = $this->tokenGenerator->generate();
		$client = new ScimClient(
			siteId: $siteId,
			name: $name,
			tokenHash: $tokenData['hash'],
			tokenPrefix: $tokenData['prefix'],
			createdBy: $actor->getId(),
		);

		$this->applyMutableFields($actor, $client, $payload);

		$this->entityManager->persist($client);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Created SCIM client "%s" (site %d)', $client->getName(), $client->getSiteId()),
			action: 'scim_client_created',
			objectType: 'ScimClient',
			objectId: $client->getId(),
			details: [
				'site_id' => $client->getSiteId(),
				'name' => $client->getName(),
				'token_prefix' => $client->getTokenPrefix(),
			],
			siteId: $client->getSiteId() > 0 ? $client->getSiteId() : null,
		);

		return ['client' => $client, 'plainToken' => $tokenData['plain']];
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public function updateClient(User $actor, ScimClient $client, array $payload): ScimClient
	{
		$this->assertActorCanManageScope($actor, $client->getSiteId());

		if (isset($payload['name'])) {
			$name = trim((string) $payload['name']);
			if ('' === $name || strlen($name) > 120) {
				throw new BadRequestHttpException('Client name must be between 1 and 120 characters.');
			}
			$client->setName($name);
		}

		$this->applyMutableFields($actor, $client, $payload);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated SCIM client "%s" (#%d)', $client->getName(), (int) $client->getId()),
			action: 'scim_client_updated',
			objectType: 'ScimClient',
			objectId: $client->getId(),
			details: [
				'site_id' => $client->getSiteId(),
				'enabled' => $client->isEnabled(),
			],
			siteId: $client->getSiteId() > 0 ? $client->getSiteId() : null,
		);

		return $client;
	}

	public function deleteClient(User $actor, ScimClient $client): void
	{
		$this->assertActorCanManageScope($actor, $client->getSiteId());
		$clientId = (int) $client->getId();
		$siteId = $client->getSiteId();
		$name = $client->getName();

		$this->memberships->removeAllForSource(
			UserGroupMembershipService::scimSourceKey($clientId),
			null,
			null,
			$siteId > 0 ? $siteId : null,
		);

		$this->entityManager->remove($client);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Deleted SCIM client "%s" (#%d)', $name, $clientId),
			action: 'scim_client_deleted',
			objectType: 'ScimClient',
			objectId: $clientId,
			details: ['site_id' => $siteId, 'name' => $name],
			siteId: $siteId > 0 ? $siteId : null,
		);
	}

	/**
	 * @return array{client: ScimClient, plainToken: string}
	 */
	public function rotateToken(User $actor, ScimClient $client, bool $revokePrevious = false, int $graceSeconds = 86400): array
	{
		$this->assertActorCanManageScope($actor, $client->getSiteId());

		$tokenData = $this->tokenGenerator->generate();
		$client->rotateToken($tokenData['hash'], $tokenData['prefix'], $revokePrevious, $graceSeconds);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Rotated SCIM token for client "%s" (#%d)', $client->getName(), (int) $client->getId()),
			action: 'scim_token_rotated',
			objectType: 'ScimClient',
			objectId: $client->getId(),
			details: [
				'revoke_previous' => $revokePrevious,
				'new_token_prefix' => $client->getTokenPrefix(),
			],
			siteId: $client->getSiteId() > 0 ? $client->getSiteId() : null,
		);

		return ['client' => $client, 'plainToken' => $tokenData['plain']];
	}

	/**
	 * Maps a SCIM external group ID to an existing non-system, non-hidden UserGroup
	 * in the same scope (owns_object = false).
	 *
	 * @param list<array{externalId: string, userGroupId: int}> $mappings
	 *
	 * @return list<ScimResource>
	 */
	public function setGroupMappings(User $actor, ScimClient $client, array $mappings): array
	{
		$this->assertActorCanManageScope($actor, $client->getSiteId());
		$clientId = (int) $client->getId();
		$clientSiteId = $client->getSiteId();

		$seenGroupIds = [];
		$seenExternalIds = [];
		$desiredByExt = [];
		foreach ($mappings as $entry) {
			$externalId = trim((string) ($entry['externalId'] ?? ''));
			$groupId = (int) ($entry['userGroupId'] ?? 0);
			if ('' === $externalId || $groupId <= 0) {
				throw new BadRequestHttpException('Each group mapping requires a non-empty externalId and positive userGroupId.');
			}
			if (isset($seenExternalIds[$externalId])) {
				throw new BadRequestHttpException(sprintf('Duplicate externalId "%s" in group mappings.', $externalId));
			}
			if (isset($seenGroupIds[$groupId])) {
				throw new BadRequestHttpException(sprintf('Duplicate userGroupId %d in group mappings.', $groupId));
			}
			$seenExternalIds[$externalId] = true;
			$seenGroupIds[$groupId] = true;

			$group = $this->userGroups->find($groupId);
			if (!$group instanceof UserGroup) {
				throw new NotFoundHttpException(sprintf('UserGroup #%d not found.', $groupId));
			}
			if ($group->isSystem() || $group->isHidden()) {
				throw new BadRequestHttpException(sprintf('UserGroup #%d is a system or hidden group and cannot be mapped.', $groupId));
			}
			if ((int) $group->getSiteId() !== $clientSiteId) {
				throw new AccessDeniedHttpException(sprintf('UserGroup #%d does not match SCIM client site scope %d.', $groupId, $clientSiteId));
			}
			$desiredByExt[$externalId] = $groupId;
		}

		$existingMapped = array_values(array_filter(
			$this->resources->findByClientAndType($clientId, ScimResource::TYPE_GROUP),
			static fn (ScimResource $r): bool => !$r->isOwnsObject(),
		));
		$existingByExt = [];
		foreach ($existingMapped as $res) {
			$ext = $res->getExternalId();
			if (null === $ext || !isset($desiredByExt[$ext]) || $res->getCmsObjectId() !== $desiredByExt[$ext]) {
				$this->entityManager->remove($res);
			} else {
				$existingByExt[$ext] = $res;
			}
		}

		$saved = [];
		foreach ($desiredByExt as $externalId => $groupId) {
			if (isset($existingByExt[$externalId])) {
				$saved[] = $existingByExt[$externalId];
				continue;
			}
			$resource = new ScimResource(
				clientId: $clientId,
				resourceType: ScimResource::TYPE_GROUP,
				scimId: Uuid::v7()->toRfc4122(),
				cmsObjectId: $groupId,
				ownsObject: false,
				externalId: $externalId,
			);
			$this->entityManager->persist($resource);
			$saved[] = $resource;
		}

		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated SCIM group mappings for client "%s" (#%d)', $client->getName(), $clientId),
			action: 'scim_client_updated',
			objectType: 'ScimClient',
			objectId: $clientId,
			details: ['group_mappings' => $desiredByExt],
			siteId: $clientSiteId > 0 ? $clientSiteId : null,
		);

		return $saved;
	}

	public function getClientOr404(int $id): ScimClient
	{
		$client = $this->clients->find($id);
		if (!$client instanceof ScimClient) {
			throw new NotFoundHttpException(sprintf('SCIM client #%d not found.', $id));
		}

		return $client;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function applyMutableFields(User $actor, ScimClient $client, array $payload): void
	{
		if (\array_key_exists('enabled', $payload)) {
			$client->setEnabled((bool) $payload['enabled']);
		}
		if (\array_key_exists('allowUserAdoption', $payload)) {
			$client->setAllowUserAdoption((bool) $payload['allowUserAdoption']);
		}
		if (\array_key_exists('ssoProviderId', $payload)) {
			if (null === $payload['ssoProviderId']) {
				$client->setSsoProviderId(null);
			} else {
				$providerId = (int) $payload['ssoProviderId'];
				if (null === $this->ssoProviders) {
					throw new AccessDeniedHttpException('SSO provider binding is unavailable.');
				}
				$provider = $this->ssoProviders->find($providerId);
				if (!$provider instanceof SsoProvider) {
					throw new NotFoundHttpException(sprintf('SSO provider #%d not found.', $providerId));
				}
				if ($provider->getSiteId() !== $client->getSiteId()) {
					throw new AccessDeniedHttpException(sprintf('SSO provider #%d (site %d) does not match SCIM client site scope %d.', $providerId, $provider->getSiteId(), $client->getSiteId()));
				}
				$client->setSsoProviderId($providerId);
			}
		}
		if (isset($payload['ssoLinkMode'])) {
			try {
				$client->setSsoLinkMode((string) $payload['ssoLinkMode']);
			} catch (\InvalidArgumentException $e) {
				throw new BadRequestHttpException($e->getMessage(), $e);
			}
		}
		if (\array_key_exists('allowPrivilegedRoleMapping', $payload)) {
			$wantPrivileged = (bool) $payload['allowPrivilegedRoleMapping'];
			if ($wantPrivileged) {
				if (!$client->isGlobal()) {
					throw new AccessDeniedHttpException('Privileged role mapping is only permitted on global SCIM clients.');
				}
				if (!$this->actorHasRole($actor, 'ROLE_SUPER_ADMIN', 0)) {
					throw new AccessDeniedHttpException('Only ROLE_SUPER_ADMIN may enable privileged role mapping.');
				}
			}
			$client->setAllowPrivilegedRoleMapping($wantPrivileged);
		}

		if (isset($payload['defaultRoles'])) {
			if (!\is_array($payload['defaultRoles'])) {
				throw new BadRequestHttpException('defaultRoles must be a list of role names.');
			}
			$defaultRoles = array_values(array_map('strval', $payload['defaultRoles']));
			$targetScope = $client->getSiteId();
			foreach ($defaultRoles as $role) {
				$this->assertRoleConfigAllowed($actor, $client, $role, $targetScope);
			}
			$client->setDefaultRoles($defaultRoles);
		}

		if (isset($payload['roleMappings'])) {
			if (!\is_array($payload['roleMappings'])) {
				throw new BadRequestHttpException('roleMappings must be a list of mapping objects.');
			}
			$validated = [];
			foreach ($payload['roleMappings'] as $entry) {
				if (!\is_array($entry)) {
					throw new BadRequestHttpException('Each role mapping must be an object.');
				}
				$scimValue = trim((string) ($entry['scimValue'] ?? ''));
				$targetRole = trim((string) ($entry['targetRole'] ?? ''));
				$scope = trim((string) ($entry['scope'] ?? 'site'));

				if ('' === $scimValue || strlen($scimValue) > 255) {
					throw new BadRequestHttpException('roleMappings[].scimValue must be 1–255 characters.');
				}
				if (!\in_array($scope, ['site', 'global'], true)) {
					throw new BadRequestHttpException('roleMappings[].scope must be "site" or "global".');
				}

				if ('global' === $scope) {
					if (!$client->isGlobal()) {
						throw new AccessDeniedHttpException('Site-scoped SCIM clients cannot map global roles.');
					}
					$scopeSiteId = 0;
				} elseif ($client->isGlobal()) {
					$scopeSiteId = isset($entry['siteId']) && is_numeric($entry['siteId']) ? (int) $entry['siteId'] : 0;
					if ($scopeSiteId <= 0 || !$this->sites->find($scopeSiteId) instanceof Site) {
						throw new BadRequestHttpException('Global SCIM client site-scope role mappings require an existing positive siteId.');
					}
				} else {
					$scopeSiteId = $client->getSiteId();
				}

				$this->assertRoleConfigAllowed($actor, $client, $targetRole, $scopeSiteId);

				$item = [
					'scimValue' => $scimValue,
					'targetRole' => $targetRole,
					'scope' => $scope,
				];
				if ('site' === $scope && $client->isGlobal()) {
					$item['siteId'] = $scopeSiteId;
				}
				$validated[] = $item;
			}
			$client->setRoleMappings($validated);
		}
	}

	/**
	 * Enforces PSE A1: every targetRole/defaultRole must be known, permitted by
	 * ManagedRoleReconciler, AND reachable from the acting admin's own roles in
	 * that scope via RoleHierarchyInterface.
	 */
	private function assertRoleConfigAllowed(User $actor, ScimClient $client, string $role, int $scopeSiteId): void
	{
		if (!$this->roleReconciler->isKnownRole($role)) {
			throw new BadRequestHttpException(sprintf('Unknown target role "%s".', $role));
		}

		if (!$this->roleReconciler->isRoleAllowed($role, $scopeSiteId, $client->getSiteId(), $client->isAllowPrivilegedRoleMapping())) {
			throw new AccessDeniedHttpException(sprintf('Role "%s" is not permitted for this SCIM client configuration.', $role));
		}

		$actorRoles = $this->getActorRolesForScope($actor, $scopeSiteId);
		$reachable = $this->roleHierarchy->getReachableRoleNames($actorRoles);
		if (!\in_array($role, $reachable, true)) {
			throw new AccessDeniedHttpException(sprintf('Cannot configure role "%s" because it exceeds your own privileges in scope %d.', $role, $scopeSiteId));
		}
	}

	private function canActorManageScope(User $actor, int $siteId): bool
	{
		if (0 === $siteId) {
			return $this->actorHasRole($actor, 'ROLE_SUPER_ADMIN', 0);
		}

		return $this->actorHasRole($actor, 'ROLE_SITE_MANAGER', $siteId);
	}

	private function assertActorCanManageScope(User $actor, int $siteId): void
	{
		if (!$this->canActorManageScope($actor, $siteId)) {
			throw new AccessDeniedHttpException(0 === $siteId ? 'Global SCIM clients require ROLE_SUPER_ADMIN.' : sprintf('Managing SCIM clients for site %d requires ROLE_SITE_MANAGER.', $siteId));
		}
	}

	private function actorHasRole(User $actor, string $requiredRole, int $scopeSiteId): bool
	{
		$reachable = $this->roleHierarchy->getReachableRoleNames($this->getActorRolesForScope($actor, $scopeSiteId));

		return \in_array($requiredRole, $reachable, true);
	}

	/**
	 * @return list<string>
	 */
	private function getActorRolesForScope(User $actor, int $scopeSiteId): array
	{
		$rolesValue = $actor->getProperties()->get('roles')?->getValue();
		if (!\is_array($rolesValue)) {
			return [];
		}

		$global = \is_array($rolesValue[0] ?? null) ? array_values(array_filter($rolesValue[0], 'is_string')) : [];
		if (0 === $scopeSiteId) {
			return $global;
		}

		$site = \is_array($rolesValue[$scopeSiteId] ?? null) ? array_values(array_filter($rolesValue[$scopeSiteId], 'is_string')) : [];

		return array_values(array_unique(array_merge($global, $site)));
	}
}
