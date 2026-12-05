<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\DBAL\Connection;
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
