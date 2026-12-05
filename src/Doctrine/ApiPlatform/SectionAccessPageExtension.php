<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine\ApiPlatform;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\IntranetPrincipalResolver;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\CMS\Value\IntranetSiteConfig;

/**
 * Enforces `section_effective_access` on API Platform `Page` collection and
 * item queries so restricted intranet pages cannot be read via `/api/pages`.
 */
final readonly class SectionAccessPageExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private IntranetPrincipalResolver $principalResolver,
		private UserGroupMembershipService $memberships,
		private SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function applyToCollection(
		QueryBuilder $queryBuilder,
		QueryNameGeneratorInterface $queryNameGenerator,
		string $resourceClass,
		?Operation $operation = null,
		array $context = [],
	): void {
		$this->applyFilter($queryBuilder, $resourceClass);
	}

	/**
	 * @param array<string, mixed> $identifiers
	 * @param array<string, mixed> $context
	 */
	public function applyToItem(
		QueryBuilder $queryBuilder,
		QueryNameGeneratorInterface $queryNameGenerator,
		string $resourceClass,
		array $identifiers,
		?Operation $operation = null,
		array $context = [],
	): void {
		$this->applyFilter($queryBuilder, $resourceClass);
	}

	private function applyFilter(QueryBuilder $queryBuilder, string $resourceClass): void
	{
		if (Page::class !== $resourceClass) {
			return;
		}

		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$user = $this->principalResolver->resolveAuthenticatedUser();

		if ($user instanceof User) {
			if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
				return;
			}
			if (null !== $currentSite && $this->siteAccessPolicy->canManageSite($user, $currentSite, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
				return;
			}
		}

		$siteConfig = IntranetSiteConfig::fromSite($currentSite);
		$viewerAuth = $user instanceof User;
		$viewerGroups = $viewerAuth && null !== $user->getId() ?
			$this->memberships->getEffectiveGroupIdsForUser((int) $user->getId()) :
			[];

		$effectiveTable = $this->tableNames->resolve('section_effective_access');
		$effectiveGroupsTable = $this->tableNames->resolve('section_effective_access_groups');
		$siteId = null !== $currentSite?->getId() ? (int) $currentSite->getId() : 0;
		$rootAlias = $queryBuilder->getRootAliases()[0] ?? 'o';
		if ($siteId <= 0) {
			$queryBuilder->andWhere('1 = 0');

			return;
		}

		// Fetch restricted/inaccessible page IDs for this viewer on the current site
		$deniedIds = $this->fetchDeniedPageIds($effectiveTable, $effectiveGroupsTable, $siteId, $viewerAuth, $viewerGroups, $siteConfig);
		if (null === $deniedIds) {
			// Site default denies all unexplicitly-public pages; allow only explicitly public/accessible pages
			$allowedIds = $this->fetchAllowedPageIds($effectiveTable, $effectiveGroupsTable, $siteId, $viewerAuth, $viewerGroups);
			if ([] === $allowedIds) {
				$queryBuilder->andWhere('1 = 0');
			} else {
				$queryBuilder->andWhere(sprintf('%s.id IN (:iikiti_sec_allowed_ids)', $rootAlias))->
					setParameter('iikiti_sec_allowed_ids', $allowedIds);
			}

			return;
		}

		if ([] !== $deniedIds) {
			$queryBuilder->andWhere(sprintf('%s.id NOT IN (:iikiti_sec_denied_ids)', $rootAlias))->
				setParameter('iikiti_sec_denied_ids', $deniedIds);
		}
	}

	/**
	 * Returns null when site default itself denies access (caller should switch to allowlist mode).
	 *
	 * @param list<int> $viewerGroups
	 *
	 * @return list<int>|null
	 */
	private function fetchDeniedPageIds(
		string $effectiveTable,
		string $effectiveGroupsTable,
		int $siteId,
		bool $viewerAuth,
		array $viewerGroups,
		IntranetSiteConfig $siteConfig,
	): ?array {
		$siteDefaultAllows = IntranetSiteConfig::MODE_PUBLIC === $siteConfig->defaultAccessMode ||
			(IntranetSiteConfig::MODE_AUTHENTICATED === $siteConfig->defaultAccessMode && $viewerAuth) ||
			(IntranetSiteConfig::MODE_RESTRICTED === $siteConfig->defaultAccessMode && $viewerAuth && [] !== array_intersect($viewerGroups, $siteConfig->defaultAllowedGroupIds));

		if (!$siteDefaultAllows) {
			return null;
		}

		$sql = sprintf(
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
		);

		$rows = $this->connection->fetchFirstColumn(
			$sql,
			[
				'siteId' => $siteId,
				'viewerAuth' => $viewerAuth,
				'groupIds' => '{'.implode(',', $viewerGroups).'}',
			],
			[
				'siteId' => ParameterType::INTEGER,
				'viewerAuth' => ParameterType::BOOLEAN,
				'groupIds' => ParameterType::STRING,
			],
		);

		return array_map(static fn (int|string $id): int => (int) $id, $rows);
	}

	/**
	 * @param list<int> $viewerGroups
	 *
	 * @return list<int>
	 */
	private function fetchAllowedPageIds(
		string $effectiveTable,
		string $effectiveGroupsTable,
		int $siteId,
		bool $viewerAuth,
		array $viewerGroups,
	): array {
		$sql = sprintf(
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
		);

		$rows = $this->connection->fetchFirstColumn(
			$sql,
			[
				'siteId' => $siteId,
				'viewerAuth' => $viewerAuth,
				'groupIds' => '{'.implode(',', $viewerGroups).'}',
			],
			[
				'siteId' => ParameterType::INTEGER,
				'viewerAuth' => ParameterType::BOOLEAN,
				'groupIds' => ParameterType::STRING,
			],
		);

		return array_map(static fn (int|string $id): int => (int) $id, $rows);
	}
}
