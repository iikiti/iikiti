<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Entity\ScimResource;
use iikiti\Extension\SsoScim\Exception\ScimException;
use iikiti\Extension\SsoScim\Protocol\ScimEtagCalculator;
use iikiti\Extension\SsoScim\Protocol\ScimFilterParser;
use iikiti\Extension\SsoScim\Protocol\ScimPatchEngine;
use iikiti\Extension\SsoScim\Protocol\ScimResourceSerializer;
use iikiti\Extension\SsoScim\Repository\ScimResourceRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Business logic for `/api/scim/v2/Groups`.
 */
class ScimGroupApi
{
	private const int MAX_MEMBERS_PER_REQUEST = 1000;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly UserGroupRepository $userGroups,
		private readonly ScimResourceRepository $resources,
		private readonly ScimFilterParser $filterParser,
		private readonly ScimPatchEngine $patchEngine,
		private readonly ScimResourceSerializer $serializer,
		private readonly ScimEtagCalculator $etagCalculator,
		private readonly UserGroupMembershipService $memberships,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?ProfilerTimer $timer = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function listGroups(
		ScimClientContext $ctx,
		?string $filter,
		int $startIndex,
		int $count,
		bool $excludeMembers,
		string $baseUrl,
	): array {
		$run = function () use ($ctx, $filter, $startIndex, $count, $excludeMembers, $baseUrl): array {
			$predicates = null !== $filter && '' !== trim($filter) ?
				$this->filterParser->parse($filter, ScimFilterParser::GROUP_ALLOWED_ATTRIBUTES) :
				[];

			$allResources = $this->resources->findByClientAndType($ctx->clientId, ScimResource::TYPE_GROUP);
			$groupIds = array_values(array_unique(array_map(
				static fn (ScimResource $r): int => $r->getCmsObjectId(),
				$allResources,
			)));

			$groupsById = [];
			if ([] !== $groupIds) {
				/** @var list<UserGroup> $loaded */
				$loaded = $this->userGroups->findBy(['id' => $groupIds], null, null, null, ['filterBySite' => false]);
				foreach ($loaded as $g) {
					if (null !== $g->getId()) {
						$groupsById[(int) $g->getId()] = $g;
					}
				}
			}

			$matchedPairs = [];
			foreach ($allResources as $resource) {
				$group = $groupsById[$resource->getCmsObjectId()] ?? null;
				if (!$group instanceof UserGroup) {
					continue;
				}
				if (!$this->matchesGroupPredicates($resource, $group, $predicates)) {
					continue;
				}
				$matchedPairs[] = [$resource, $group];
			}

			$total = \count($matchedPairs);
			$offset = max(0, $startIndex - 1);
			$limit = max(0, min(200, $count));
			$pagePairs = $limit > 0 ? \array_slice($matchedPairs, $offset, $limit) : [];

			// Hoist client user-resource lookup once for the paginated page (no N+1).
			$scimByCmsId = [];
			if ([] !== $pagePairs) {
				foreach ($this->resources->findByClientAndType($ctx->clientId, ScimResource::TYPE_USER) as $ur) {
					$scimByCmsId[$ur->getCmsObjectId()] = $ur->getScimId();
				}
			}

			$page = [];
			foreach ($pagePairs as [$resource, $group]) {
				$members = $this->resolveGroupMembersWithMap((int) $group->getId(), $scimByCmsId);
				$serialized = $this->serializer->serializeGroup($resource, $group, $members, $baseUrl, $excludeMembers);
				$page[] = $serialized['data'];
			}

			return [
				'schemas' => ['urn:ietf:params:scim:api:messages:2.0:ListResponse'],
				'totalResults' => $total,
				'startIndex' => max(1, $startIndex),
				'itemsPerPage' => \count($page),
				'Resources' => $page,
			];
		};

		return null !== $this->timer ?
			$this->timer->measure('iikiti.scim.groups.list', $run, 'scim') :
			$run();
	}

	/**
	 * @return array{status: int, data?: array<string, mixed>, etag: string}
	 */
	public function getGroup(
		ScimClientContext $ctx,
		string $scimId,
		bool $excludeMembers,
		string $baseUrl,
		?string $ifNoneMatch = null,
	): array {
		$resource = $this->resources->findOneByClientTypeAndScimId($ctx->clientId, ScimResource::TYPE_GROUP, $scimId);
		if (!$resource instanceof ScimResource) {
			throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('Group "%s" not found.', $scimId));
		}

		$group = $this->userGroups->find($resource->getCmsObjectId());
		if (!$group instanceof UserGroup) {
			throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('Group "%s" not found.', $scimId));
		}

		$members = $this->resolveGroupMembersForSerialization($ctx, (int) $group->getId());
		$serialized = $this->serializer->serializeGroup($resource, $group, $members, $baseUrl, $excludeMembers);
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
	public function createGroup(ScimClientContext $ctx, array $payload, string $baseUrl): array
	{
		$displayName = trim((string) ($payload['displayName'] ?? ''));
		if ('' === $displayName || strlen($displayName) > 120) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'displayName is required and must be 1–120 characters.', 'invalidValue');
		}

		$externalId = isset($payload['externalId']) && \is_string($payload['externalId']) && '' !== trim($payload['externalId']) ?
			trim($payload['externalId']) :
			null;

		$memberScimIds = $this->extractMemberScimIds($payload['members'] ?? []);
		$memberUserIds = $this->resolveManagedUserIds($ctx, $memberScimIds);

		try {
			$result = $this->entityManager->wrapInTransaction(function () use ($ctx, $displayName, $externalId, $memberUserIds, $baseUrl): array {
				if (null !== $externalId && null !== $this->resources->findOneByClientTypeAndExternalId($ctx->clientId, ScimResource::TYPE_GROUP, $externalId)) {
					throw new ScimException(Response::HTTP_CONFLICT, sprintf('A group with externalId "%s" already exists for this client.', $externalId), 'uniqueness');
				}

				$scimId = Uuid::v7()->toRfc4122();
				$slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $displayName) ?? 'group');
				$slug = trim($slug, '-');
				$uniqueName = sprintf('scim-%d-%s-%s', $ctx->clientId, substr($slug ?: 'group', 0, 32), substr($scimId, 0, 8));

				$group = new UserGroup();
				$group->setSiteId($ctx->siteId);
				$group->setName($uniqueName);
				$group->setLabel($displayName);
				$group->setSystem(false);
				$group->setHidden(false);
				$group->setPermissions([]);

				$this->entityManager->persist($group);
				$this->entityManager->flush();

				$resource = new ScimResource(
					clientId: $ctx->clientId,
					resourceType: ScimResource::TYPE_GROUP,
					scimId: $scimId,
					cmsObjectId: (int) $group->getId(),
					ownsObject: true,
					externalId: $externalId,
				);
				$this->entityManager->persist($resource);
				$this->entityManager->flush();

				$sourceKey = UserGroupMembershipService::scimSourceKey($ctx->clientId);
				if ([] !== $memberUserIds) {
					$this->memberships->setSourceMembers($sourceKey, $group, $memberUserIds, $ctx->siteId, 'system');
				}

				$members = $this->resolveGroupMembersForSerialization($ctx, (int) $group->getId());

				return [
					'serialized' => $this->serializer->serializeGroup($resource, $group, $members, $baseUrl),
					'groupId' => $group->getId(),
					'scimId' => $scimId,
				];
			});
		} catch (UniqueConstraintViolationException $e) {
			throw new ScimException(Response::HTTP_CONFLICT, 'SCIM group uniqueness conflict.', 'uniqueness', $e);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Created SCIM group "%s" (client #%d)', $displayName, $ctx->clientId),
			action: 'scim_group_created',
			objectType: 'UserGroup',
			objectId: $result['groupId'],
			details: ['client_id' => $ctx->clientId, 'scim_id' => $result['scimId']],
			actorType: 'system',
			siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
		);

		return $result['serialized'];
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array{data: array<string, mixed>, etag: string}
	 */
	public function replaceGroup(ScimClientContext $ctx, string $scimId, array $payload, string $baseUrl, ?string $ifMatch = null): array
	{
		return $this->mutateGroup($ctx, $scimId, $baseUrl, $ifMatch, function (array $current) use ($payload): array {
			return [
				'displayName' => trim((string) ($payload['displayName'] ?? $current['displayName'] ?? '')),
				'externalId' => isset($payload['externalId']) && \is_string($payload['externalId']) ? trim($payload['externalId']) : null,
				'members' => $this->extractMemberScimIds($payload['members'] ?? []),
			];
		});
	}

	/**
	 * @param array<string, mixed> $patchPayload
	 *
	 * @return array{data: array<string, mixed>, etag: string}
	 */
	public function patchGroup(ScimClientContext $ctx, string $scimId, array $patchPayload, string $baseUrl, ?string $ifMatch = null): array
	{
		$run = fn (): array => $this->mutateGroup(
			$ctx,
			$scimId,
			$baseUrl,
			$ifMatch,
			fn (array $current): array => $this->patchEngine->applyGroupPatch($current, $patchPayload),
		);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.scim.groups.patch', $run, 'scim') :
			$run();
	}

	public function deleteGroup(ScimClientContext $ctx, string $scimId, string $baseUrl, ?string $ifMatch = null): void
	{
		$this->entityManager->wrapInTransaction(function () use ($ctx, $scimId, $baseUrl, $ifMatch): void {
			$resource = $this->resources->findOneByClientTypeAndScimId($ctx->clientId, ScimResource::TYPE_GROUP, $scimId, forUpdate: true);
			if (!$resource instanceof ScimResource) {
				throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('Group "%s" not found.', $scimId));
			}

			$group = $this->userGroups->find($resource->getCmsObjectId());
			if (!$group instanceof UserGroup) {
				throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('Group "%s" not found.', $scimId));
			}

			if ($group->isSystem() || $group->isHidden()) {
				throw new ScimException(Response::HTTP_FORBIDDEN, 'System or hidden groups cannot be deleted via SCIM.');
			}
			if ((int) $group->getSiteId() !== $ctx->siteId) {
				throw new ScimException(Response::HTTP_FORBIDDEN, 'Group does not belong to this SCIM client scope.');
			}

			if (null !== $ifMatch) {
				$members = $this->resolveGroupMembersForSerialization($ctx, (int) $group->getId());
				$current = $this->serializer->serializeGroup($resource, $group, $members, $baseUrl);
				if (!$this->etagCalculator->matchesHeader($ifMatch, $current['etag'])) {
					throw new ScimException(Response::HTTP_PRECONDITION_FAILED, 'ETag precondition failed.', 'preconditionFailed');
				}
			}

			$sourceKey = UserGroupMembershipService::scimSourceKey($ctx->clientId);
			$this->memberships->setSourceMembers($sourceKey, $group, [], $ctx->siteId, 'system');

			$groupId = (int) $group->getId();
			$owns = $resource->isOwnsObject();
			$this->entityManager->remove($resource);
			if ($owns) {
				$this->entityManager->remove($group);
			}
			$this->entityManager->flush();

			$this->auditRecorder?->record(
				summary: sprintf('Deleted SCIM group #%d (owned: %s, client #%d)', $groupId, $owns ? 'yes' : 'no', $ctx->clientId),
				action: 'scim_group_deleted',
				objectType: 'UserGroup',
				objectId: $groupId,
				details: ['client_id' => $ctx->clientId, 'scim_id' => $scimId, 'owns_object' => $owns],
				actorType: 'system',
				siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
			);
		});
	}

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $transformer
	 *
	 * @return array{data: array<string, mixed>, etag: string}
	 */
	private function mutateGroup(
		ScimClientContext $ctx,
		string $scimId,
		string $baseUrl,
		?string $ifMatch,
		callable $transformer,
	): array {
		return $this->entityManager->wrapInTransaction(function () use ($ctx, $scimId, $baseUrl, $ifMatch, $transformer): array {
			$resource = $this->resources->findOneByClientTypeAndScimId($ctx->clientId, ScimResource::TYPE_GROUP, $scimId, forUpdate: true);
			if (!$resource instanceof ScimResource) {
				throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('Group "%s" not found.', $scimId));
			}

			$group = $this->userGroups->find($resource->getCmsObjectId());
			if (!$group instanceof UserGroup) {
				throw new ScimException(Response::HTTP_NOT_FOUND, sprintf('Group "%s" not found.', $scimId));
			}

			if ($group->isSystem() || $group->isHidden()) {
				throw new ScimException(Response::HTTP_FORBIDDEN, 'System or hidden groups cannot be modified via SCIM.');
			}
			if ((int) ($group->getSiteId() ?? 0) !== $ctx->siteId) {
				throw new ScimException(Response::HTTP_FORBIDDEN, 'Group does not belong to this SCIM client scope.');
			}

			$currentMembers = $this->resolveGroupMembersForSerialization($ctx, (int) $group->getId());
			$currentSerialized = $this->serializer->serializeGroup($resource, $group, $currentMembers, $baseUrl);
			if (null !== $ifMatch && !$this->etagCalculator->matchesHeader($ifMatch, $currentSerialized['etag'])) {
				throw new ScimException(Response::HTTP_PRECONDITION_FAILED, 'ETag precondition failed.', 'preconditionFailed');
			}

			$state = [
				'displayName' => (string) ($group->getLabel() ?? $group->getName() ?? ''),
				'externalId' => $resource->getExternalId(),
				'members' => array_map(static fn (array $m): string => $m['value'], $currentMembers),
			];
			$next = $transformer($state);

			$nextDisplay = trim((string) ($next['displayName'] ?? ''));
			if ('' !== $nextDisplay && $nextDisplay !== $group->getLabel() && $resource->isOwnsObject()) {
				$group->setLabel($nextDisplay);
			}
			if (\array_key_exists('externalId', $next)) {
				$nextExt = \is_string($next['externalId']) && '' !== trim($next['externalId']) ? trim($next['externalId']) : null;
				if (null !== $nextExt && $nextExt !== $resource->getExternalId()) {
					$conflict = $this->resources->findOneByClientTypeAndExternalId($ctx->clientId, ScimResource::TYPE_GROUP, $nextExt);
					if ($conflict instanceof ScimResource && $conflict->getId() !== $resource->getId()) {
						throw new ScimException(Response::HTTP_CONFLICT, sprintf('externalId "%s" is already in use.', $nextExt), 'uniqueness');
					}
				}
				$resource->setExternalId($nextExt);
			}

			/** @var list<string> $nextMemberScimIds */
			$nextMemberScimIds = \is_array($next['members'] ?? null) ? array_values(array_map('strval', $next['members'])) : [];
			if (\count($nextMemberScimIds) > self::MAX_MEMBERS_PER_REQUEST) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Members array exceeds maximum of %d items.', self::MAX_MEMBERS_PER_REQUEST), 'tooMany');
			}
			$nextMemberUserIds = $this->resolveManagedUserIds($ctx, $nextMemberScimIds);

			$sourceKey = UserGroupMembershipService::scimSourceKey($ctx->clientId);
			$diff = $this->memberships->setSourceMembers($sourceKey, $group, $nextMemberUserIds, $ctx->siteId, 'system');

			$resource->touch();
			$this->entityManager->flush();

			if ([] !== $diff['added'] || [] !== $diff['removed']) {
				$this->auditRecorder?->record(
					summary: sprintf('Updated members for SCIM group #%d (client #%d)', (int) $group->getId(), $ctx->clientId),
					action: 'scim_group_members_changed',
					objectType: 'UserGroup',
					objectId: $group->getId(),
					details: ['client_id' => $ctx->clientId, 'added' => $diff['added'], 'removed' => $diff['removed']],
					actorType: 'system',
					siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
				);
			}

			$this->auditRecorder?->record(
				summary: sprintf('Updated SCIM group #%d (client #%d)', (int) $group->getId(), $ctx->clientId),
				action: 'scim_group_updated',
				objectType: 'UserGroup',
				objectId: $group->getId(),
				details: ['client_id' => $ctx->clientId, 'scim_id' => $scimId],
				actorType: 'system',
				siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
			);

			$updatedMembers = $this->resolveGroupMembersForSerialization($ctx, (int) $group->getId());

			return $this->serializer->serializeGroup($resource, $group, $updatedMembers, $baseUrl);
		});
	}

	/**
	 * @return list<string>
	 */
	private function extractMemberScimIds(mixed $members): array
	{
		if (!\is_array($members)) {
			return [];
		}
		if (\count($members) > self::MAX_MEMBERS_PER_REQUEST) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Members array exceeds maximum of %d items.', self::MAX_MEMBERS_PER_REQUEST), 'tooMany');
		}
		$ids = [];
		foreach ($members as $entry) {
			if (\is_array($entry) && isset($entry['value']) && \is_string($entry['value']) && '' !== trim($entry['value'])) {
				$ids[] = trim($entry['value']);
			}
		}

		return array_values(array_unique($ids));
	}

	/**
	 * @param list<string> $scimIds
	 *
	 * @return list<int>
	 */
	private function resolveManagedUserIds(ScimClientContext $ctx, array $scimIds): array
	{
		$unique = array_values(array_unique($scimIds));
		if ([] === $unique) {
			return [];
		}

		$found = $this->resources->findByClientTypeAndScimIds($ctx->clientId, ScimResource::TYPE_USER, $unique);
		$byScimId = [];
		foreach ($found as $res) {
			$byScimId[$res->getScimId()] = $res->getCmsObjectId();
		}

		$userIds = [];
		foreach ($unique as $scimId) {
			if (!isset($byScimId[$scimId])) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Member "%s" is not a user managed by this SCIM client.', $scimId), 'invalidValue');
			}
			$userIds[] = $byScimId[$scimId];
		}

		return array_values(array_unique($userIds));
	}

	/**
	 * @return list<array{value: string}>
	 */
	private function resolveGroupMembersForSerialization(ScimClientContext $ctx, int $groupId): array
	{
		$cmsUserIds = $this->memberships->getMemberIdsForGroup($groupId);
		if ([] === $cmsUserIds) {
			return [];
		}

		$userResources = $this->resources->findByClientTypeAndCmsObjectIds($ctx->clientId, ScimResource::TYPE_USER, $cmsUserIds);
		$scimByCmsId = [];
		foreach ($userResources as $r) {
			$scimByCmsId[$r->getCmsObjectId()] = $r->getScimId();
		}

		return $this->resolveGroupMembersWithMap($groupId, $scimByCmsId, $cmsUserIds);
	}

	/**
	 * @param array<int, string> $scimByCmsId
	 * @param list<int>|null     $preloadedCmsUserIds
	 *
	 * @return list<array{value: string}>
	 */
	private function resolveGroupMembersWithMap(int $groupId, array $scimByCmsId, ?array $preloadedCmsUserIds = null): array
	{
		$cmsUserIds = $preloadedCmsUserIds ?? $this->memberships->getMemberIdsForGroup($groupId);
		$members = [];
		foreach ($cmsUserIds as $uid) {
			if (isset($scimByCmsId[$uid])) {
				$members[] = ['value' => $scimByCmsId[$uid]];
			}
		}

		return $members;
	}

	/**
	 * @param list<array{attribute: string, value: string|bool}> $predicates
	 */
	private function matchesGroupPredicates(ScimResource $resource, UserGroup $group, array $predicates): bool
	{
		foreach ($predicates as $pred) {
			$attr = $pred['attribute'];
			$val = (string) $pred['value'];

			if ('id' === $attr && $resource->getScimId() !== $val) {
				return false;
			}
			if ('externalid' === $attr && (string) ($resource->getExternalId() ?? '') !== $val) {
				return false;
			}
			if ('displayname' === $attr && 0 !== strcasecmp((string) ($group->getLabel() ?? $group->getName() ?? ''), $val)) {
				return false;
			}
		}

		return true;
	}
}
