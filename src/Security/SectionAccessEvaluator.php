<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\DigitalAssetFolder;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Value\IntranetSiteConfig;

/**
 * Evaluates effective section/folder/site access for a viewer in O(1) using
 * the materialized `section_effective_access` projection and `user_group_memberships`.
 */
class SectionAccessEvaluator
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly UserGroupMembershipService $memberships,
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	public function evaluate(?User $user, DbObject $object, ?Site $site = null): SectionAccessDecision
	{
		$resolvedSite = $site ?? (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		if ($object instanceof AbstractDigitalAsset) {
			$folder = $object->getFolder();

			return null !== $folder ?
				$this->evaluate($user, $folder, $resolvedSite) :
				$this->evaluateSiteDefault($user, $resolvedSite);
		}
		if (!$object instanceof Page && !$object instanceof DigitalAssetFolder) {
			return $this->evaluateSiteDefault($user, $resolvedSite);
		}

		$objectId = (int) ($object->getId() ?? 0);
		$effective = $this->resolveEffectivePolicy($objectId, $resolvedSite);

		return $this->decide($user, $resolvedSite, $effective['mode'], $effective['groups']);
	}

	public function evaluateSiteDefault(?User $user, ?Site $site = null): SectionAccessDecision
	{
		$resolvedSite = $site ?? (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		$config = IntranetSiteConfig::fromSite($resolvedSite);

		return $this->decide(
			$user,
			$resolvedSite,
			$config->defaultAccessMode,
			IntranetSiteConfig::MODE_RESTRICTED === $config->defaultAccessMode ? $config->defaultAllowedGroupIds : [],
		);
	}

	public function isPubliclyAccessible(DbObject $object, ?Site $site = null): bool
	{
		$resolvedSite = $site ?? (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		if ($object instanceof AbstractDigitalAsset) {
			$folder = $object->getFolder();

			return null !== $folder ?
				$this->isPubliclyAccessible($folder, $resolvedSite) :
				!IntranetSiteConfig::fromSite($resolvedSite)->isIntranetMode();
		}
		if (!$object instanceof Page && !$object instanceof DigitalAssetFolder) {
			return !IntranetSiteConfig::fromSite($resolvedSite)->isIntranetMode();
		}

		$objectId = (int) ($object->getId() ?? 0);
		$effective = $this->resolveEffectivePolicy($objectId, $resolvedSite);

		return SectionAccessManager::MODE_PUBLIC === $effective['mode'];
	}

	public function getEffectiveRevision(int $objectId): int
	{
		if ($objectId <= 0) {
			return 1;
		}

		$table = $this->tableNames->resolve('section_effective_access');
		$rev = $this->connection->fetchOne(
			sprintf('SELECT effective_revision FROM %s WHERE object_id = :id', $table),
			['id' => $objectId],
		);

		return false !== $rev && null !== $rev ? (int) $rev : 1;
	}

	/**
	 * Computes a single-query pre-LIMIT DQL filter for `Page` queries (used by
	 * `ObjectsQuerySource` so restricted pages do not truncate `LIMIT N` blocks).
	 *
	 * @return array{mode: 'allow_all'|'deny_list'|'allow_list', ids: list<int>}
	 */
	public function getPageAccessFilterForDql(?User $user, ?Site $site, ?int $fallbackSiteId = null): array
	{
		if ($user instanceof User) {
			if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
				return ['mode' => 'allow_all', 'ids' => []];
			}
			if (null !== $site && $this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
				return ['mode' => 'allow_all', 'ids' => []];
			}
		}

		$siteId = null !== $site?->getId() ? (int) $site->getId() : ($fallbackSiteId ?? 0);
		if ($siteId <= 0) {
			return ['mode' => 'allow_list', 'ids' => []];
		}

		$siteConfig = IntranetSiteConfig::fromSite($site);
		$viewerAuth = $user instanceof User;
		$viewerGroups = $viewerAuth && null !== $user->getId() ?
			$this->memberships->getEffectiveGroupIdsForUser((int) $user->getId()) :
			[];

		$effectiveTable = $this->tableNames->resolve('section_effective_access');
		$effectiveGroupsTable = $this->tableNames->resolve('section_effective_access_groups');

		$siteDefaultAllows = IntranetSiteConfig::MODE_PUBLIC === $siteConfig->defaultAccessMode ||
			(IntranetSiteConfig::MODE_AUTHENTICATED === $siteConfig->defaultAccessMode && $viewerAuth) ||
			(IntranetSiteConfig::MODE_RESTRICTED === $siteConfig->defaultAccessMode && $viewerAuth && [] !== array_intersect($viewerGroups, $siteConfig->defaultAllowedGroupIds));

		$params = [
			'siteId' => $siteId,
			'viewerAuth' => $viewerAuth,
			'groupIds' => '{'.implode(',', $viewerGroups).'}',
		];
		$types = [
			'siteId' => ParameterType::INTEGER,
			'viewerAuth' => ParameterType::BOOLEAN,
			'groupIds' => ParameterType::STRING,
		];

		if ($siteDefaultAllows) {
			$rows = $this->connection->fetchFirstColumn(
				sprintf(
					"SELECT sea.object_id FROM %s sea
					WHERE sea.object_type = 'page' AND sea.site_id = :siteId
					AND (
						(sea.effective_mode = 'authenticated' AND :viewerAuth = FALSE)
						OR (sea.effective_mode = 'restricted' AND (
							:viewerAuth = FALSE
							OR NOT EXISTS (
								SELECT 1 FROM %s seag
								WHERE seag.object_id = sea.object_id AND seag.group_id = ANY(CAST(:groupIds AS bigint[]))
							)
						))
					)",
					$effectiveTable,
					$effectiveGroupsTable,
				),
				$params,
				$types,
			);

			return [
				'mode' => 'deny_list',
				'ids' => array_map(static fn (int|string $id): int => (int) $id, $rows),
			];
		}

		$rows = $this->connection->fetchFirstColumn(
			sprintf(
				"SELECT sea.object_id FROM %s sea
				WHERE sea.object_type = 'page' AND sea.site_id = :siteId
				AND (
					sea.effective_mode = 'public'
					OR (sea.effective_mode = 'authenticated' AND :viewerAuth = TRUE)
					OR (sea.effective_mode = 'restricted' AND :viewerAuth = TRUE AND EXISTS (
						SELECT 1 FROM %s seag
						WHERE seag.object_id = sea.object_id AND seag.group_id = ANY(CAST(:groupIds AS bigint[]))
					))
				)",
				$effectiveTable,
				$effectiveGroupsTable,
			),
			$params,
			$types,
		);

		return [
			'mode' => 'allow_list',
			'ids' => array_map(static fn (int|string $id): int => (int) $id, $rows),
		];
	}

	/**
	 * Batch-evaluates effective access decisions for a set of DigitalAssetFolder
	 * (or section) IDs using at most two DBAL queries and a single membership lookup.
	 *
	 * @param list<int> $folderIds
	 *
	 * @return array<int, SectionAccessDecision>
	 */
	public function evaluateFolderModes(?User $user, array $folderIds, ?Site $site = null): array
	{
		$normalizedIds = array_values(array_unique(array_filter($folderIds, static fn (int $id): bool => $id > 0)));
		if ([] === $normalizedIds) {
			return [];
		}

		$resolvedSite = $site ?? (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		$defaultDecision = $this->evaluateSiteDefault($user, $resolvedSite);

		$isAdmin = $user instanceof User && (
			$this->siteAccessPolicy->isGlobalAdmin($user) ||
			(null !== $resolvedSite && $this->siteAccessPolicy->canManageSite($user, $resolvedSite, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))
		);
		if ($isAdmin) {
			return array_fill_keys($normalizedIds, SectionAccessDecision::ALLOW);
		}

		$effectiveTable = $this->tableNames->resolve('section_effective_access');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT object_id, effective_mode FROM %s WHERE object_id IN (:ids)', $effectiveTable),
			['ids' => $normalizedIds],
			['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
		);

		$modesById = [];
		$restrictedIds = [];
		foreach ($rows as $row) {
			$oid = (int) ($row['object_id'] ?? 0);
			$mode = (string) ($row['effective_mode'] ?? SectionAccessManager::MODE_INHERIT);
			if ($oid <= 0 || SectionAccessManager::MODE_INHERIT === $mode) {
				continue;
			}
			$modesById[$oid] = $mode;
			if (SectionAccessManager::MODE_RESTRICTED === $mode) {
				$restrictedIds[] = $oid;
			}
		}

		$groupsById = [];
		$viewerGroups = [];
		if ($user instanceof User && [] !== $restrictedIds) {
			$groupsTable = $this->tableNames->resolve('section_effective_access_groups');
			$groupRows = $this->connection->fetchAllAssociative(
				sprintf('SELECT object_id, group_id FROM %s WHERE object_id IN (:ids)', $groupsTable),
				['ids' => $restrictedIds],
				['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
			);
			foreach ($groupRows as $row) {
				$groupsById[(int) $row['object_id']][] = (int) $row['group_id'];
			}
			$userId = (int) ($user->getId() ?? 0);
			if ($userId > 0) {
				$viewerGroups = $this->memberships->getEffectiveGroupIdsForUser($userId);
			}
		}

		$decisions = [];
		foreach ($normalizedIds as $id) {
			if (!isset($modesById[$id])) {
				$decisions[$id] = $defaultDecision;
				continue;
			}
			$mode = $modesById[$id];
			if (SectionAccessManager::MODE_PUBLIC === $mode) {
				$decisions[$id] = SectionAccessDecision::ALLOW;
			} elseif (!$user instanceof User) {
				$decisions[$id] = SectionAccessDecision::REQUIRE_LOGIN;
			} elseif (SectionAccessManager::MODE_AUTHENTICATED === $mode) {
				$decisions[$id] = SectionAccessDecision::ALLOW;
			} elseif (SectionAccessManager::MODE_RESTRICTED === $mode) {
				$allowed = $groupsById[$id] ?? [];
				$decisions[$id] = [] !== $allowed && [] !== array_intersect($viewerGroups, $allowed) ?
					SectionAccessDecision::ALLOW :
					SectionAccessDecision::DENY_FORBIDDEN;
			} else {
				$decisions[$id] = $defaultDecision;
			}
		}

		return $decisions;
	}

	/**
	 * @return array{mode: string, groups: list<int>}
	 */
	private function resolveEffectivePolicy(int $objectId, ?Site $site): array
	{
		$siteConfig = IntranetSiteConfig::fromSite($site);
		$fallback = [
			'mode' => $siteConfig->defaultAccessMode,
			'groups' => IntranetSiteConfig::MODE_RESTRICTED === $siteConfig->defaultAccessMode ? $siteConfig->defaultAllowedGroupIds : [],
		];

		if ($objectId <= 0) {
			return $fallback;
		}

		$effectiveTable = $this->tableNames->resolve('section_effective_access');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT effective_mode FROM %s WHERE object_id = :id', $effectiveTable),
			['id' => $objectId],
		);

		if (!\is_array($row) || SectionAccessManager::MODE_INHERIT === $row['effective_mode']) {
			return $fallback;
		}

		$mode = (string) $row['effective_mode'];
		if (SectionAccessManager::MODE_RESTRICTED !== $mode) {
			return ['mode' => $mode, 'groups' => []];
		}

		$groupsTable = $this->tableNames->resolve('section_effective_access_groups');
		$groups = array_map(
			static fn (int|string $v): int => (int) $v,
			$this->connection->fetchFirstColumn(
				sprintf('SELECT group_id FROM %s WHERE object_id = :id', $groupsTable),
				['id' => $objectId],
			),
		);

		return ['mode' => $mode, 'groups' => $groups];
	}

	/**
	 * @param list<int> $allowedGroupIds
	 */
	private function decide(?User $user, ?Site $site, string $mode, array $allowedGroupIds): SectionAccessDecision
	{
		if (SectionAccessManager::MODE_PUBLIC === $mode) {
			return SectionAccessDecision::ALLOW;
		}

		if (!$user instanceof User) {
			return SectionAccessDecision::REQUIRE_LOGIN;
		}

		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return SectionAccessDecision::ALLOW;
		}

		if (null !== $site && $this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return SectionAccessDecision::ALLOW;
		}

		if (SectionAccessManager::MODE_AUTHENTICATED === $mode) {
			return SectionAccessDecision::ALLOW;
		}

		$userId = (int) ($user->getId() ?? 0);
		if ($userId <= 0 || [] === $allowedGroupIds) {
			return SectionAccessDecision::DENY_FORBIDDEN;
		}

		$userGroups = $this->memberships->getEffectiveGroupIdsForUser($userId);

		return [] !== array_intersect($userGroups, $allowedGroupIds) ?
			SectionAccessDecision::ALLOW :
			SectionAccessDecision::DENY_FORBIDDEN;
	}
}
