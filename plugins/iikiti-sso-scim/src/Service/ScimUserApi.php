<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\ManagedRoleReconciler;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserDeactivationService;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\SsoOidc\Entity\SsoUserIdentity;
use iikiti\Extension\SsoOidc\Repository\SsoUserIdentityRepository;
use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Entity\ScimResource;
use iikiti\Extension\SsoScim\Exception\ScimException;
use iikiti\Extension\SsoScim\Protocol\ScimEtagCalculator;
use iikiti\Extension\SsoScim\Protocol\ScimFilterParser;
use iikiti\Extension\SsoScim\Protocol\ScimPatchEngine;
use iikiti\Extension\SsoScim\Protocol\ScimResourceSerializer;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use iikiti\Extension\SsoScim\Repository\ScimResourceRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Business logic for `/api/scim/v2/Users` (create, adopt, list, get, put, patch, delete).
 */
class ScimUserApi
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly UserRepository $users,
		private readonly ScimResourceRepository $resources,
		private readonly ScimClientRepository $clients,
		private readonly ScimFilterParser $filterParser,
		private readonly ScimPatchEngine $patchEngine,
		private readonly ScimResourceSerializer $serializer,
		private readonly ScimEtagCalculator $etagCalculator,
		private readonly ManagedRoleReconciler $roleReconciler,
		private readonly UserDeactivationService $deactivationService,
		private readonly UserGroupMembershipService $memberships,
		private readonly UserGroupRepository $userGroups,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly ?SsoUserIdentityRepository $ssoIdentities = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?ProfilerTimer $timer = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function listUsers(
		ScimClientContext $ctx,
		?string $filter,
		int $startIndex,
		int $count,
		string $baseUrl,
	): array {
		$run = function () use ($ctx, $filter, $startIndex, $count, $baseUrl): array {
			$predicates = null !== $filter && '' !== trim($filter) ?
				$this->filterParser->parse($filter, ScimFilterParser::USER_ALLOWED_ATTRIBUTES) :
				[];

			$allResources = $this->resources->findByClientAndType($ctx->clientId, ScimResource::TYPE_USER);
			$userIds = array_values(array_unique(array_map(
				static fn (ScimResource $r): int => $r->getCmsObjectId(),
				$allResources,
			)));

			$usersById = [];
			if ([] !== $userIds) {
				/** @var list<User> $loaded */
				$loaded = $this->users->findBy(['id' => $userIds], null, null, null, ['filterBySite' => false]);
				foreach ($loaded as $u) {
					if (null !== $u->getId()) {
						$usersById[(int) $u->getId()] = $u;
					}
				}
			}

			$matchedPairs = [];
			foreach ($allResources as $resource) {
				$user = $usersById[$resource->getCmsObjectId()] ?? null;
				if (!$user instanceof User) {
					continue;
				}
				if (!$this->matchesUserPredicates($resource, $user, $predicates)) {
					continue;
				}
				$matchedPairs[] = [$resource, $user];
			}

			$total = \count($matchedPairs);
			$offset = max(0, $startIndex - 1);
			$limit = max(0, min(200, $count));
			$pagePairs = $limit > 0 ? \array_slice($matchedPairs, $offset, $limit) : [];
			$page = array_map(
				fn (array $pair): array => $this->serializer->serializeUser($pair[0], $pair[1], $baseUrl)['data'],
				$pagePairs,
			);

			return [
				'schemas' => ['urn:ietf:params:scim:api:messages:2.0:ListResponse'],
				'totalResults' => $total,
				'startIndex' => max(1, $startIndex),
				'itemsPerPage' => \count($page),
				'Resources' => $page,
			];
		};

		return null !== $this->timer ?
			$this->timer->measure('iikiti.scim.users.list', $run, 'scim') :
			$run();
	}

	/**
	 * @return array{status: int, data?: array<string, mixed>, etag: string}
	 */
	public function getUser(ScimClientContext $ctx, string $scimId, string $baseUrl, ?string $ifNoneMatch = null): array
	{
		$resource = $this->resources->findOneByClientTypeAndScimId($ctx->clientId, ScimResource::TYPE_USER, $scimId);
		if (!$resource instanceof ScimResource) {
			throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('User "%s" not found.', $scimId));
		}

		$user = $this->users->find($resource->getCmsObjectId());
		if (!$user instanceof User) {
			throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('User "%s" not found.', $scimId));
		}

		$serialized = $this->serializer->serializeUser($resource, $user, $baseUrl);
		if (null !== $ifNoneMatch && $this->etagCalculator->matchesHeader($ifNoneMatch, $serialized['etag'])) {
			return ['status' => Response::HTTP_NOT_MODIFIED, 'etag' => $serialized['etag']];
		}

		return ['status' => Response::HTTP_OK, 'data' => $serialized['data'], 'etag' => $serialized['etag']];
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array{data: array<string, mixed>, etag: string}
	 */
	public function createUser(ScimClientContext $ctx, array $payload, string $baseUrl): array
	{
		if (\array_key_exists('password', $payload) && null !== $payload['password']) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Setting password via SCIM is not supported.', 'mutability');
		}

		$userName = $this->normalizeUsername((string) ($payload['userName'] ?? ''));
		$externalId = isset($payload['externalId']) && \is_string($payload['externalId']) && '' !== trim($payload['externalId']) ?
			trim($payload['externalId']) :
			null;
		$primaryEmail = $this->extractPrimaryEmail($payload['emails'] ?? null);
		$active = \array_key_exists('active', $payload) ? ScimPatchEngine::coerceBoolean($payload['active']) : true;

		try {
			$created = $this->entityManager->wrapInTransaction(function () use ($ctx, $payload, $userName, $externalId, $primaryEmail, $active, $baseUrl): array {
				if (null !== $externalId && null !== $this->resources->findOneByClientTypeAndExternalId($ctx->clientId, ScimResource::TYPE_USER, $externalId)) {
					throw new ScimException(Response::HTTP_CONFLICT, sprintf('A user with externalId "%s" already exists for this client.', $externalId), 'uniqueness');
				}

				$existingByUsername = $this->users->loadUserByUsername($userName);
				$existingByEmail = null !== $primaryEmail ? $this->findUniqueUserByEmail($primaryEmail) : null;

				$adopted = false;
				$user = null;

				if ($ctx->client->isAllowUserAdoption()) {
					$candidate = $this->resolveAdoptionCandidate($ctx, $existingByUsername, $existingByEmail);
					if ($candidate instanceof User) {
						$user = $candidate;
						$adopted = true;
					}
				}

				if (!$user instanceof User) {
					if ($existingByUsername instanceof User) {
						throw new ScimException(Response::HTTP_CONFLICT, sprintf('Username "%s" already exists.', $userName), 'uniqueness');
					}
					if ($existingByEmail instanceof User) {
						throw new ScimException(Response::HTTP_CONFLICT, sprintf('Email "%s" already belongs to another account.', (string) $primaryEmail), 'uniqueness');
					}

					$user = new User();
					$user->setSiteId(0);
					$this->setUserProperty($user, 'username', $userName);
					if (null !== $primaryEmail) {
						$this->setUserProperty($user, 'emails', [$primaryEmail]);
					}
					$this->setUserProperty($user, 'roles', []);
					$this->entityManager->persist($user);
					$this->entityManager->flush();
				} else {
					if (null !== $this->resources->findOneByClientTypeAndCmsObjectId($ctx->clientId, ScimResource::TYPE_USER, (int) $user->getId())) {
						throw new ScimException(Response::HTTP_CONFLICT, 'User is already managed by this SCIM client.', 'uniqueness');
					}
				}

				$resource = new ScimResource(
					clientId: $ctx->clientId,
					resourceType: ScimResource::TYPE_USER,
					scimId: Uuid::v7()->toRfc4122(),
					cmsObjectId: (int) $user->getId(),
					ownsObject: !$adopted,
					externalId: $externalId,
				);
				$resource->setActive($active);
				$resource->setAttributes($this->extractStoredAttributes($payload));
				$this->entityManager->persist($resource);

				$this->syncRolesForUser($ctx, $resource, $user, $payload['roles'] ?? null);
				$this->maybePreLinkSsoIdentity($ctx, $resource, $user);

				$this->entityManager->flush();

				if (!$active) {
					$this->applyDeactivation($ctx, $resource, $user, false);
				}

				return [
					'serialized' => $this->serializer->serializeUser($resource, $user, $baseUrl),
					'user' => $user,
					'resource' => $resource,
					'adopted' => $adopted,
				];
			});
		} catch (UniqueConstraintViolationException $e) {
			throw new ScimException(Response::HTTP_CONFLICT, 'SCIM user uniqueness conflict.', 'uniqueness', $e);
		}

		/** @var User $createdUser */
		$createdUser = $created['user'];
		/** @var ScimResource $createdResource */
		$createdResource = $created['resource'];
		$adopted = (bool) $created['adopted'];

		$this->auditRecorder?->record(
			summary: sprintf(
				'%s SCIM user "%s" (client #%d)',
				$adopted ? 'Adopted' : 'Created',
				(string) $createdUser->getUsername(),
				$ctx->clientId,
			),
			action: $adopted ? 'scim_user_adopted' : 'scim_user_created',
			objectType: 'User',
			objectId: $createdUser->getId(),
			details: [
				'client_id' => $ctx->clientId,
				'scim_id' => $createdResource->getScimId(),
				'owns_object' => $createdResource->isOwnsObject(),
			],
			actorType: 'system',
			siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
		);

		return $created['serialized'];
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array{data: array<string, mixed>, etag: string}
	 */
	public function replaceUser(ScimClientContext $ctx, string $scimId, array $payload, string $baseUrl, ?string $ifMatch = null): array
	{
		if (\array_key_exists('password', $payload) && null !== $payload['password']) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Setting password via SCIM is not supported.', 'mutability');
		}

		return $this->mutateUser($ctx, $scimId, $baseUrl, $ifMatch, static fn (array $current): array => $payload);
	}

	/**
	 * @param array<string, mixed> $patchPayload
	 *
	 * @return array{data: array<string, mixed>, etag: string}
	 */
	public function patchUser(ScimClientContext $ctx, string $scimId, array $patchPayload, string $baseUrl, ?string $ifMatch = null): array
	{
		return $this->mutateUser(
			$ctx,
			$scimId,
			$baseUrl,
			$ifMatch,
			fn (array $current): array => $this->patchEngine->applyUserPatch($current, $patchPayload),
		);
	}

	/**
	 * Soft deprovision (D4): deactivate/revoke credentials, remove SCIM-owned
	 * memberships & managed roles, mark resource inactive, keep User row.
	 */
	public function deleteUser(ScimClientContext $ctx, string $scimId, string $baseUrl, ?string $ifMatch = null): void
	{
		$this->entityManager->wrapInTransaction(function () use ($ctx, $scimId, $baseUrl, $ifMatch): void {
			$resource = $this->resources->findOneByClientTypeAndScimId($ctx->clientId, ScimResource::TYPE_USER, $scimId, forUpdate: true);
			if (!$resource instanceof ScimResource) {
				throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('User "%s" not found.', $scimId));
			}

			$user = $this->users->find($resource->getCmsObjectId());
			if (!$user instanceof User) {
				throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('User "%s" not found.', $scimId));
			}

			if (null !== $ifMatch) {
				$current = $this->serializer->serializeUser($resource, $user, $baseUrl);
				if (!$this->etagCalculator->matchesHeader($ifMatch, $current['etag'])) {
					throw new ScimException(Response::HTTP_PRECONDITION_FAILED, 'ETag precondition failed.', 'preconditionFailed');
				}
			}

			$this->applyDeactivation($ctx, $resource, $user, isDelete: true);
		});
	}

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $transformer
	 *
	 * @return array{data: array<string, mixed>, etag: string}
	 */
	private function mutateUser(
		ScimClientContext $ctx,
		string $scimId,
		string $baseUrl,
		?string $ifMatch,
		callable $transformer,
	): array {
		$roleReduced = false;
		$userRef = null;

		$result = $this->entityManager->wrapInTransaction(function () use ($ctx, $scimId, $baseUrl, $ifMatch, $transformer, &$roleReduced, &$userRef): array {
			$resource = $this->resources->findOneByClientTypeAndScimId($ctx->clientId, ScimResource::TYPE_USER, $scimId, forUpdate: true);
			if (!$resource instanceof ScimResource) {
				throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('User "%s" not found.', $scimId));
			}

			$user = $this->users->find($resource->getCmsObjectId());
			if (!$user instanceof User) {
				throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('User "%s" not found.', $scimId));
			}
			$userRef = $user;

			$currentSerialized = $this->serializer->serializeUser($resource, $user, $baseUrl);
			if (null !== $ifMatch && !$this->etagCalculator->matchesHeader($ifMatch, $currentSerialized['etag'])) {
				throw new ScimException(Response::HTTP_PRECONDITION_FAILED, 'ETag precondition failed.', 'preconditionFailed');
			}

			$next = $transformer($currentSerialized['data']);
			if (\array_key_exists('password', $next) && null !== $next['password']) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, 'Setting password via SCIM is not supported.', 'mutability');
			}

			$nextUserName = isset($next['userName']) && \is_string($next['userName']) ?
				$this->normalizeUsername($next['userName']) :
				(string) $user->getUsername();
			$nextEmail = $this->extractPrimaryEmail($next['emails'] ?? null);
			$nextExternalId = isset($next['externalId']) && \is_string($next['externalId']) && '' !== trim($next['externalId']) ?
				trim($next['externalId']) :
				null;
			$nextActive = \array_key_exists('active', $next) ? ScimPatchEngine::coerceBoolean($next['active']) : $resource->isActive();

			if (\array_key_exists('externalId', $next)) {
				if (null !== $nextExternalId && $nextExternalId !== $resource->getExternalId()) {
					$conflict = $this->resources->findOneByClientTypeAndExternalId($ctx->clientId, ScimResource::TYPE_USER, $nextExternalId);
					if ($conflict instanceof ScimResource && $conflict->getId() !== $resource->getId()) {
						throw new ScimException(Response::HTTP_CONFLICT, sprintf('externalId "%s" is already in use.', $nextExternalId), 'uniqueness');
					}
				}
				$resource->setExternalId($nextExternalId);
			}

			$canMutateIdentity = $ctx->isGlobal() ||
				($resource->isOwnsObject() && $this->isUserConfinedToSite($user, $ctx->siteId, $ctx->clientId));

			$identityChanged = $nextUserName !== (string) $user->getUsername() ||
				(null !== $nextEmail && [$nextEmail] !== ($user->getEmails() ?? []));

			$previousAttrs = $resource->getAttributes();
			if ($identityChanged) {
				if ($canMutateIdentity) {
					if ($nextUserName !== (string) $user->getUsername()) {
						$dup = $this->users->loadUserByUsername($nextUserName);
						if ($dup instanceof User && $dup->getId() !== $user->getId()) {
							throw new ScimException(Response::HTTP_CONFLICT, sprintf('Username "%s" already exists.', $nextUserName), 'uniqueness');
						}
						$this->setUserProperty($user, 'username', $nextUserName);
					}
					if (null !== $nextEmail) {
						$dupEmail = $this->findUniqueUserByEmail($nextEmail);
						if ($dupEmail instanceof User && $dupEmail->getId() !== $user->getId()) {
							throw new ScimException(Response::HTTP_CONFLICT, sprintf('Email "%s" already belongs to another account.', $nextEmail), 'uniqueness');
						}
						$this->setUserProperty($user, 'emails', [$nextEmail]);
					}
				} else {
					// Preserve previous emails attribute so serializer does not serve suppressed email.
					if (\array_key_exists('emails', $previousAttrs)) {
						$next['emails'] = $previousAttrs['emails'];
					} else {
						unset($next['emails']);
					}
					$this->auditRecorder?->record(
						summary: sprintf('Suppressed identity change for user #%d from site SCIM client #%d', (int) $user->getId(), $ctx->clientId),
						action: 'scim_identity_change_suppressed',
						objectType: 'User',
						objectId: $user->getId(),
						details: ['client_id' => $ctx->clientId, 'scim_id' => $resource->getScimId()],
						actorType: 'system',
						siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
						flush: false,
					);
				}
			}

			$nextAttrs = $this->extractStoredAttributes($next);
			if (isset($previousAttrs['_last_unmapped_roles'])) {
				$nextAttrs['_last_unmapped_roles'] = $previousAttrs['_last_unmapped_roles'];
			}
			$resource->setAttributes($nextAttrs);
			$roleReduced = $this->syncRolesForUser($ctx, $resource, $user, $next['roles'] ?? null);
			$this->maybePreLinkSsoIdentity($ctx, $resource, $user);

			$wasActive = $resource->isActive();
			if (!$nextActive && ($wasActive || ($ctx->isGlobal() && $user->isActive()))) {
				$this->applyDeactivation($ctx, $resource, $user, isDelete: false);
			} elseif ($nextActive && !$wasActive) {
				$this->applyReactivation($ctx, $resource, $user);
			} else {
				$resource->setActive($nextActive);
				$this->entityManager->flush();
			}

			$this->auditRecorder?->record(
				summary: sprintf('Updated SCIM user "%s" (client #%d)', (string) $user->getUsername(), $ctx->clientId),
				action: 'scim_user_updated',
				objectType: 'User',
				objectId: $user->getId(),
				details: ['client_id' => $ctx->clientId, 'scim_id' => $resource->getScimId()],
				actorType: 'system',
				siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
			);

			return $this->serializer->serializeUser($resource, $user, $baseUrl);
		});

		// PSE A2: explicitly revoke sessions after commit on any managed-role reduction.
		if ($roleReduced && $userRef instanceof User && $userRef->isActive()) {
			$this->deactivationService->revokeSessions(
				$userRef,
				'scim_role_reduction',
				$ctx->siteId > 0 ? $ctx->siteId : null,
				'system',
			);
		}

		return $result;
	}

	private function applyDeactivation(ScimClientContext $ctx, ScimResource $resource, User $user, bool $isDelete): void
	{
		$source = sprintf('scim:%d', $ctx->clientId);
		$resource->setActive(false);

		if ($ctx->isGlobal()) {
			try {
				$this->deactivationService->deactivate($user, $source, null, 'system');
			} catch (\DomainException $e) {
				throw new ScimException(Response::HTTP_CONFLICT, $e->getMessage(), 'mutability', $e);
			}

			if ($isDelete) {
				$this->memberships->removeAllForSource($source, (int) $user->getId(), 'system', null);
				$this->clearManagedRoles($ctx, $resource, $user);
			}

			$this->entityManager->flush();

			$this->auditRecorder?->record(
				summary: sprintf('%s user #%d via global SCIM client #%d', $isDelete ? 'Deprovisioned' : 'Deactivated', (int) $user->getId(), $ctx->clientId),
				action: $isDelete ? 'scim_user_deprovisioned' : 'scim_user_deactivated',
				objectType: 'User',
				objectId: $user->getId(),
				details: ['client_id' => $ctx->clientId, 'scim_id' => $resource->getScimId()],
				actorType: 'system',
			);

			return;
		}

		// Site-scoped client (D3): strip site-N managed roles & this client's memberships, revoke sessions; never globally disable.
		$this->memberships->removeAllForSource($source, (int) $user->getId(), 'system', $ctx->siteId);
		$this->clearManagedRoles($ctx, $resource, $user);
		$this->entityManager->flush();
		$this->deactivationService->revokeSessions($user, $isDelete ? 'scim_site_deprovision' : 'scim_site_deactivate', $ctx->siteId, 'system');

		$this->auditRecorder?->record(
			summary: sprintf('%s user #%d from site %d via SCIM client #%d', $isDelete ? 'Deprovisioned' : 'Deactivated', (int) $user->getId(), $ctx->siteId, $ctx->clientId),
			action: $isDelete ? 'scim_user_deprovisioned' : 'scim_user_deactivated',
			objectType: 'User',
			objectId: $user->getId(),
			details: ['client_id' => $ctx->clientId, 'scim_id' => $resource->getScimId()],
			actorType: 'system',
			siteId: $ctx->siteId,
		);
	}

	private function applyReactivation(ScimClientContext $ctx, ScimResource $resource, User $user): void
	{
		$resource->setActive(true);

		// R1: Site clients never change global account_status.
		if (!$ctx->isGlobal()) {
			$this->entityManager->flush();

			return;
		}

		// Global client may reactivate ONLY when deactivated by a global SCIM client.
		$deactivationSource = $user->getDeactivationSource();
		if (!$user->isActive() && null !== $deactivationSource && str_starts_with($deactivationSource, 'scim:')) {
			$sourceClientId = (int) substr($deactivationSource, 5);
			$sourceClient = $sourceClientId > 0 ? $this->clients->find($sourceClientId) : null;
			if ($sourceClient instanceof ScimClient && $sourceClient->isGlobal()) {
				$this->deactivationService->reactivate($user, sprintf('scim:%d', $ctx->clientId), null, 'system');
				$this->auditRecorder?->record(
					summary: sprintf('Reactivated user #%d via global SCIM client #%d', (int) $user->getId(), $ctx->clientId),
					action: 'scim_user_reactivated',
					objectType: 'User',
					objectId: $user->getId(),
					details: ['client_id' => $ctx->clientId, 'scim_id' => $resource->getScimId()],
					actorType: 'system',
				);
			}
		}

		$this->entityManager->flush();
	}

	/**
	 * Reconciles `defaultRoles` + `roleMappings` against the received `roles` attribute.
	 *
	 * @return bool true if any managed role was removed (caller must revoke sessions after commit)
	 */
	private function syncRolesForUser(ScimClientContext $ctx, ScimResource $resource, User $user, mixed $rawRoles): bool
	{
		$receivedValues = [];
		if (\is_array($rawRoles)) {
			foreach ($rawRoles as $entry) {
				if (\is_array($entry) && isset($entry['value']) && \is_string($entry['value']) && '' !== trim($entry['value'])) {
					$receivedValues[] = trim($entry['value']);
				} elseif (\is_string($entry) && '' !== trim($entry)) {
					$receivedValues[] = trim($entry);
				}
			}
		}
		$receivedValues = array_values(array_unique($receivedValues));

		$desiredByScope = [];
		$defaultScope = $ctx->siteId;
		foreach ($ctx->client->getDefaultRoles() as $role) {
			if ($this->roleReconciler->isRoleAllowed($role, $defaultScope, $ctx->siteId, $ctx->client->isAllowPrivilegedRoleMapping())) {
				$desiredByScope[$defaultScope][] = $role;
			}
		}

		$mappedValues = [];
		foreach ($ctx->client->getRoleMappings() as $mapping) {
			$scimValue = $mapping['scimValue'];
			$targetRole = $mapping['targetRole'];
			$scope = $mapping['scope'];

			if (!\in_array($scimValue, $receivedValues, true)) {
				continue;
			}
			$mappedValues[] = $scimValue;

			$scopeSiteId = 'global' === $scope ?
				0 :
				($ctx->isGlobal() ? (int) ($mapping['siteId'] ?? 0) : $ctx->siteId);

			if ($scopeSiteId < 0 || ('site' === $scope && $ctx->isGlobal() && 0 === $scopeSiteId)) {
				continue;
			}

			if ($this->roleReconciler->isRoleAllowed($targetRole, $scopeSiteId, $ctx->siteId, $ctx->client->isAllowPrivilegedRoleMapping())) {
				$desiredByScope[$scopeSiteId][] = $targetRole;
			}
		}

		$unmapped = array_values(array_diff($receivedValues, $mappedValues));
		sort($unmapped);
		$attrs = $resource->getAttributes();
		$prevUnmapped = \is_array($attrs['_last_unmapped_roles'] ?? null) ? $attrs['_last_unmapped_roles'] : [];
		if ([] !== $unmapped && $unmapped !== $prevUnmapped) {
			$attrs['_last_unmapped_roles'] = $unmapped;
			$resource->setAttributes($attrs);
			$this->auditRecorder?->record(
				summary: sprintf('Ignored unmapped SCIM role values for user #%d', (int) $user->getId()),
				action: 'scim_role_unmapped',
				objectType: 'User',
				objectId: $user->getId(),
				details: ['client_id' => $ctx->clientId, 'unmapped_values' => $unmapped],
				actorType: 'system',
				siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
			);
		}

		$previousManaged = [];
		foreach ($resource->getManagedRoles() as $scopeKey => $roles) {
			$previousManaged[(int) $scopeKey] = $roles;
		}

		$scopes = array_values(array_unique(array_merge(array_keys($desiredByScope), array_keys($previousManaged))));
		$otherClaimed = $this->collectOtherClaimedRoles($user, $ctx->clientId);

		// Guard: never remove the last active ROLE_SUPER_ADMIN / ROLE_SYSTEM holder's role.
		$prevGlobal = $previousManaged[0] ?? [];
		$nextGlobal = $desiredByScope[0] ?? [];
		$removingSuper = array_intersect(
			array_diff($prevGlobal, $nextGlobal, $otherClaimed[0] ?? []),
			ManagedRoleReconciler::PRIVILEGED_ROLES,
		);
		if ([] !== $removingSuper && $this->deactivationService->isLastActiveSuperAdmin($user)) {
			throw new ScimException(Response::HTTP_CONFLICT, 'Cannot remove ROLE_SUPER_ADMIN/ROLE_SYSTEM from the last active super administrator.', 'mutability');
		}

		$result = $this->roleReconciler->reconcile(
			$user,
			$ctx->siteId,
			$desiredByScope,
			$previousManaged,
			$scopes,
			$otherClaimed,
		);

		foreach ($result['managed'] as $scopeSiteId => $managed) {
			$resource->setManagedRolesForScope($scopeSiteId, $managed);
		}

		if ($result['changed']) {
			$this->auditRecorder?->record(
				summary: sprintf('Synchronized SCIM roles for user #%d (client #%d)', (int) $user->getId(), $ctx->clientId),
				action: 'scim_roles_synced',
				objectType: 'User',
				objectId: $user->getId(),
				details: [
					'client_id' => $ctx->clientId,
					'before' => $previousManaged,
					'after' => $result['managed'],
				],
				actorType: 'system',
				siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
			);
		}

		return [] !== $result['removed'];
	}

	private function clearManagedRoles(ScimClientContext $ctx, ScimResource $resource, User $user): void
	{
		$previousManaged = [];
		foreach ($resource->getManagedRoles() as $scopeKey => $roles) {
			$previousManaged[(int) $scopeKey] = $roles;
		}
		if ([] === $previousManaged) {
			return;
		}

		$otherClaimed = $this->collectOtherClaimedRoles($user, $ctx->clientId);
		$result = $this->roleReconciler->reconcile(
			$user,
			$ctx->siteId,
			[],
			$previousManaged,
			array_keys($previousManaged),
			$otherClaimed,
		);
		foreach ($result['managed'] as $scopeSiteId => $managed) {
			$resource->setManagedRolesForScope($scopeSiteId, $managed);
		}
	}

	/**
	 * @return array<int, list<string>>
	 */
	private function collectOtherClaimedRoles(User $user, int $excludeClientId): array
	{
		$userId = (int) ($user->getId() ?? 0);
		if ($userId <= 0) {
			return [];
		}

		$claimed = [];
		foreach ($this->resources->findAllByCmsObjectId(ScimResource::TYPE_USER, $userId) as $other) {
			if ($other->getClientId() === $excludeClientId) {
				continue;
			}
			foreach ($other->getManagedRoles() as $scopeKey => $roles) {
				$s = (int) $scopeKey;
				$claimed[$s] = array_values(array_unique(array_merge($claimed[$s] ?? [], $roles)));
			}
		}

		if (null !== $this->ssoIdentities) {
			foreach ($this->ssoIdentities->findBy(['userId' => $userId]) as $identity) {
				if (!$identity instanceof SsoUserIdentity) {
					continue;
				}
				foreach ($identity->getManagedRoles() as $scopeKey => $roles) {
					$s = (int) $scopeKey;
					$claimed[$s] = array_values(array_unique(array_merge($claimed[$s] ?? [], $roles)));
				}
			}
		}

		return $claimed;
	}

	private function maybePreLinkSsoIdentity(ScimClientContext $ctx, ScimResource $resource, User $user): void
	{
		$providerId = $ctx->client->getSsoProviderId();
		$externalId = $resource->getExternalId();
		if (null === $providerId || null === $externalId || ScimClient::SSO_LINK_EXTERNAL_ID !== $ctx->client->getSsoLinkMode() || null === $this->ssoIdentities) {
			return;
		}

		// PSE M3: Site clients may pre-link only site-confined users.
		if (!$ctx->isGlobal() && !$this->isUserConfinedToSite($user, $ctx->siteId, $ctx->clientId)) {
			return;
		}

		$existing = $this->ssoIdentities->findByProviderAndSubject($providerId, $externalId);
		if ($existing instanceof SsoUserIdentity) {
			if ($existing->getUserId() !== (int) $user->getId()) {
				throw new ScimException(Response::HTTP_CONFLICT, 'External ID is already linked to a different SSO user identity.', 'uniqueness');
			}

			return;
		}

		$emails = $user->getEmails() ?? [];
		$identity = new SsoUserIdentity(
			$providerId,
			(int) $user->getId(),
			$externalId,
			\is_string($emails[0] ?? null) ? $emails[0] : null,
		);
		$this->entityManager->persist($identity);
	}

	private function resolveAdoptionCandidate(ScimClientContext $ctx, ?User $byUsername, ?User $byEmail): ?User
	{
		// PSE M3: Site clients adopt by email ONLY, never by userName.
		if (!$ctx->isGlobal()) {
			$candidate = $byEmail;
		} else {
			if ($byUsername instanceof User && $byEmail instanceof User && $byUsername->getId() !== $byEmail->getId()) {
				throw new ScimException(Response::HTTP_CONFLICT, 'Ambiguous adoption match between userName and email.', 'uniqueness');
			}
			$candidate = $byUsername ?? $byEmail;
		}

		if (!$candidate instanceof User || null === $candidate->getId()) {
			return null;
		}

		if ($this->siteAccessPolicy->isGlobalAdmin($candidate)) {
			throw new ScimException(Response::HTTP_CONFLICT, 'Global administrator accounts cannot be adopted by SCIM.', 'uniqueness');
		}

		if ($this->resources->isOwnedByOtherClient(ScimResource::TYPE_USER, (int) $candidate->getId(), $ctx->clientId)) {
			throw new ScimException(Response::HTTP_CONFLICT, 'User is already owned by another SCIM client.', 'uniqueness');
		}

		if (!$ctx->isGlobal() && !$this->isUserConfinedToSite($candidate, $ctx->siteId, $ctx->clientId, requireSiteMembership: true)) {
			throw new ScimException(Response::HTTP_CONFLICT, 'Site-scoped SCIM clients cannot adopt users with roles or memberships outside their site.', 'uniqueness');
		}

		return $candidate;
	}

	private function isUserConfinedToSite(User $user, int $siteId, int $clientId = 0, bool $requireSiteMembership = false): bool
	{
		$hasSiteMembership = false;
		$rolesValue = $user->getProperties()->get('roles')?->getValue();
		if (\is_array($rolesValue)) {
			foreach ($rolesValue as $scopeKey => $roles) {
				if (!\is_array($roles) || [] === $roles) {
					continue;
				}
				if ((int) $scopeKey !== $siteId) {
					return false;
				}
				$hasSiteMembership = true;
			}
		}

		$userId = (int) ($user->getId() ?? 0);
		if ($userId > 0) {
			$groupIds = $this->memberships->getEffectiveGroupIdsForUser($userId);
			if ([] !== $groupIds) {
				/** @var list<UserGroup> $groups */
				$groups = $this->userGroups->findBy(['id' => $groupIds], null, null, null, ['filterBySite' => false]);
				foreach ($groups as $group) {
					if ((int) $group->getSiteId() !== $siteId) {
						return false;
					}
					$hasSiteMembership = true;
				}
			}

			foreach ($this->resources->findAllByCmsObjectId(ScimResource::TYPE_USER, $userId) as $other) {
				if ($clientId > 0 && $other->getClientId() === $clientId) {
					continue;
				}

				return false;
			}
		}

		return !$requireSiteMembership || $hasSiteMembership;
	}

	private function findUniqueUserByEmail(string $email): ?User
	{
		$needle = strtolower(trim($email));
		$conn = $this->entityManager->getConnection();
		$tableName = $this->tableNames->resolve('object_properties');

		/** @var list<array{object_id: int|string}> $rows */
		$rows = $conn->fetchAllAssociative(
			sprintf(
				"SELECT DISTINCT object_id FROM %s WHERE name = 'emails' AND EXISTS (SELECT 1 FROM jsonb_array_elements_text(CASE WHEN jsonb_typeof(value::jsonb) = 'array' THEN value::jsonb ELSE '[]'::jsonb END) AS elem WHERE lower(trim(elem)) = :email) LIMIT 2",
				$tableName,
			),
			['email' => $needle],
		);

		if (\count($rows) > 1) {
			throw new ScimException(Response::HTTP_CONFLICT, 'Multiple CMS accounts share this email address.', 'uniqueness');
		}
		if (0 === \count($rows)) {
			return null;
		}

		$user = $this->users->find((int) $rows[0]['object_id']);

		return $user instanceof User ? $user : null;
	}

	/**
	 * @param list<array{attribute: string, value: string|bool}> $predicates
	 */
	private function matchesUserPredicates(ScimResource $resource, User $user, array $predicates): bool
	{
		foreach ($predicates as $pred) {
			$attr = $pred['attribute'];
			$val = $pred['value'];

			if ('id' === $attr && $resource->getScimId() !== $val) {
				return false;
			}
			if ('externalid' === $attr && (string) ($resource->getExternalId() ?? '') !== $val) {
				return false;
			}
			if ('username' === $attr && 0 !== strcasecmp((string) ($user->getUsername() ?? ''), (string) $val)) {
				return false;
			}
			if ('active' === $attr && ($resource->isActive() && $user->isActive()) !== (bool) $val) {
				return false;
			}
			if ('emails.value' === $attr || 'emails[type eq "work"].value' === $attr) {
				$emails = array_map(static fn (string $e): string => strtolower(trim($e)), $user->getEmails() ?? []);
				if (!\in_array(strtolower((string) $val), $emails, true)) {
					return false;
				}
			}
		}

		return true;
	}

	private function normalizeUsername(string $raw): string
	{
		$trimmed = trim($raw);
		if ('' === $trimmed || strlen($trimmed) > 255) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'userName is required and must be 1–255 characters.', 'invalidValue');
		}

		return preg_replace('/[^a-zA-Z0-9._@-]/', '_', $trimmed) ?? $trimmed;
	}

	private function extractPrimaryEmail(mixed $emails): ?string
	{
		if (!\is_array($emails)) {
			return null;
		}

		$fallback = null;
		foreach ($emails as $entry) {
			if (!\is_array($entry) || !isset($entry['value']) || !\is_string($entry['value']) || '' === trim($entry['value'])) {
				continue;
			}
			$val = trim($entry['value']);
			if (!empty($entry['primary']) || 'work' === strtolower((string) ($entry['type'] ?? ''))) {
				return $val;
			}
			$fallback ??= $val;
		}

		return $fallback;
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array<string, mixed>
	 */
	private function extractStoredAttributes(array $payload): array
	{
		$stored = [];
		foreach (['name', 'displayName', 'emails', 'roles', ScimResourceSerializer::ENTERPRISE_USER_SCHEMA] as $key) {
			if (\array_key_exists($key, $payload)) {
				$stored[$key] = $payload[$key];
			}
		}

		return $stored;
	}

	private function setUserProperty(User $user, string $name, mixed $value): void
	{
		$prop = $user->getProperties()->get($name);
		if (!$prop instanceof ObjectProperty) {
			$prop = new ObjectProperty();
			$prop->setName($name);
			$prop->setObject($user);
			$user->getProperties()->set($name, $prop);
		}
		$prop->setValue($value);
	}
}
