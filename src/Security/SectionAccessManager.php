<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\DigitalAssetFolder;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Web\Page\PagePathManager;

/**
 * Persists explicit per-section/folder access rules and maintains the
 * materialized `section_effective_access` projection for O(1) runtime checks
 * and SQL-level Search/Sitemap/DAM filtering.
 */
class SectionAccessManager
{
	public const string MODE_INHERIT = 'inherit';
	public const string MODE_PUBLIC = 'public';
	public const string MODE_AUTHENTICATED = 'authenticated';
	public const string MODE_RESTRICTED = 'restricted';

	/** @var list<string> */
	public const array VALID_RULE_MODES = [
		self::MODE_INHERIT,
		self::MODE_PUBLIC,
		self::MODE_AUTHENTICATED,
		self::MODE_RESTRICTED,
	];

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly UserGroupRepository $userGroups,
		private readonly SiteRepository $sites,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?DatabaseCacheManager $cacheManager = null,
		private readonly ?RenderedFragmentCache $renderedFragmentCache = null,
		private readonly ?CacheTagInvalidator $cacheTagInvalidator = null,
		private readonly ?CacheTag $cacheTag = null,
	) {
	}

	/**
	 * @param list<int> $allowedGroupIds
	 */
	public function setRule(DbObject $target, string $accessMode, array $allowedGroupIds = []): void
	{
		$objectType = $this->resolveObjectType($target);
		$objectId = (int) ($target->getId() ?? 0);
		if ($objectId <= 0) {
			throw new \InvalidArgumentException('Target object must be persisted before setting access rules.');
		}

		$mode = strtolower(trim($accessMode));
		if (!\in_array($mode, self::VALID_RULE_MODES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid section access mode "%s".', $accessMode));
		}

		$normalizedGroups = self::MODE_RESTRICTED === $mode ?
			$this->validateAllowedGroups($target, $objectType, $allowedGroupIds) :
			[];

		$siteId = $target instanceof Page ? (int) $target->getSiteId() : 0;
		$rulesTable = $this->tableNames->resolve('section_access_rules');
		$ruleGroupsTable = $this->tableNames->resolve('section_access_rule_groups');

		$this->connection->transactional(function () use ($rulesTable, $ruleGroupsTable, $objectId, $objectType, $siteId, $mode, $normalizedGroups, $target): void {
			$this->connection->executeStatement(
				sprintf(
					'INSERT INTO %s (object_id, object_type, site_id, access_mode, rule_revision, updated_at)
					VALUES (:objectId, :objectType, :siteId, :mode, 1, NOW())
					ON CONFLICT (object_id) DO UPDATE SET
						access_mode = EXCLUDED.access_mode,
						site_id = EXCLUDED.site_id,
						rule_revision = %s.rule_revision + 1,
						updated_at = NOW()',
					$rulesTable,
					$rulesTable,
				),
				[
					'objectId' => $objectId,
					'objectType' => $objectType,
					'siteId' => $siteId,
					'mode' => $mode,
				],
			);

			$this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE object_id = :objectId', $ruleGroupsTable),
				['objectId' => $objectId],
			);

			foreach ($normalizedGroups as $groupId) {
				$this->connection->executeStatement(
					sprintf('INSERT INTO %s (object_id, group_id) VALUES (:objectId, :groupId) ON CONFLICT DO NOTHING', $ruleGroupsTable),
					['objectId' => $objectId, 'groupId' => $groupId],
				);
			}

			if ($target instanceof Page) {
				$this->recomputePageSubtreeInternal($objectId, $siteId);
			} elseif ($target instanceof DigitalAssetFolder) {
				$this->recomputeFolderSubtreeInternal($objectId);
			}
		});

		$this->cacheManager?->invalidate(DbObject::class);
		if (null !== $this->renderedFragmentCache) {
			$this->renderedFragmentCache->invalidateTags([RenderedFragmentCache::CMS_DEPENDENCY_TAG]);
		}
		if (null !== $this->cacheTagInvalidator && $siteId > 0) {
			$this->cacheTagInvalidator->invalidate($siteId, [($this->cacheTag ?? new CacheTag(''))->site($siteId)], highPriority: true);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Updated %s #%d access mode to %s', $objectType, $objectId, $mode),
			action: 'section_access_updated',
			objectType: $objectType,
			objectId: $objectId,
			details: [
				'access_mode' => $mode,
				'allowed_group_ids' => $normalizedGroups,
			],
			siteId: $siteId,
		);
	}

	/**
	 * @return array{mode: string, allowedGroupIds: list<int>, effectiveMode: string, inheritedFromObjectId: ?int, effectiveGroupIds: list<int>, effectiveRevision: int}
	 */
	public function getPolicyForObject(DbObject $target, ?Site $site = null): array
	{
		$objectId = (int) ($target->getId() ?? 0);
		$rulesTable = $this->tableNames->resolve('section_access_rules');
		$ruleGroupsTable = $this->tableNames->resolve('section_access_rule_groups');
		$effectiveTable = $this->tableNames->resolve('section_effective_access');
		$effectiveGroupsTable = $this->tableNames->resolve('section_effective_access_groups');

		$ruleRow = $objectId > 0 ?
			$this->connection->fetchAssociative(
				sprintf('SELECT access_mode FROM %s WHERE object_id = :id', $rulesTable),
				['id' => $objectId],
			) :
			false;

		$ruleGroups = $objectId > 0 ?
			array_map(
				static fn (int|string $v): int => (int) $v,
				$this->connection->fetchFirstColumn(
					sprintf('SELECT group_id FROM %s WHERE object_id = :id ORDER BY group_id ASC', $ruleGroupsTable),
					['id' => $objectId],
				),
			) :
			[];

		$effRow = $objectId > 0 ?
			$this->connection->fetchAssociative(
				sprintf('SELECT effective_mode, inherited_from_object_id, effective_revision FROM %s WHERE object_id = :id', $effectiveTable),
				['id' => $objectId],
			) :
			false;

		$effGroups = $objectId > 0 ?
			array_map(
				static fn (int|string $v): int => (int) $v,
				$this->connection->fetchFirstColumn(
					sprintf('SELECT group_id FROM %s WHERE object_id = :id ORDER BY group_id ASC', $effectiveGroupsTable),
					['id' => $objectId],
				),
			) :
			[];

		$siteConfig = IntranetSiteConfig::fromSite($site);
		$effectiveMode = \is_array($effRow) ? (string) $effRow['effective_mode'] : self::MODE_INHERIT;
		if (self::MODE_INHERIT === $effectiveMode) {
			$effectiveMode = $siteConfig->defaultAccessMode;
			$effGroups = IntranetSiteConfig::MODE_RESTRICTED === $effectiveMode ? $siteConfig->defaultAllowedGroupIds : [];
		}

		return [
			'mode' => \is_array($ruleRow) ? (string) $ruleRow['access_mode'] : self::MODE_INHERIT,
			'allowedGroupIds' => $ruleGroups,
			'effectiveMode' => $effectiveMode,
			'inheritedFromObjectId' => \is_array($effRow) && null !== $effRow['inherited_from_object_id'] ? (int) $effRow['inherited_from_object_id'] : null,
			'effectiveGroupIds' => $effGroups,
			'effectiveRevision' => \is_array($effRow) ? (int) $effRow['effective_revision'] : 1,
		];
	}

	public function recomputeSubtreeForPage(Page $page): void
	{
		$pageId = (int) ($page->getId() ?? 0);
		if ($pageId <= 0) {
			return;
		}
		$this->connection->transactional(function () use ($pageId, $page): void {
			$this->recomputePageSubtreeInternal($pageId, (int) $page->getSiteId());
		});
	}

	public function recomputeSubtreeForFolder(DigitalAssetFolder $folder): void
	{
		$folderId = (int) ($folder->getId() ?? 0);
		if ($folderId <= 0) {
			return;
		}
		$this->connection->transactional(function () use ($folderId): void {
			$this->recomputeFolderSubtreeInternal($folderId);
		});
	}

	public function rebuildAllForSite(?int $siteId = null): int
	{
		$count = 0;
		$objectLookup = $this->tableNames->resolve('object_lookup');

		if (null !== $siteId) {
			/** @var list<int|string> $rootPages */
			$rootPages = $this->connection->fetchFirstColumn(
				sprintf("SELECT id FROM %s WHERE type = 'page' AND site_id = :siteId AND page_parent_id IS NULL", $objectLookup),
				['siteId' => $siteId],
			);
			$this->connection->transactional(function () use ($rootPages, $siteId, &$count): void {
				foreach ($rootPages as $pid) {
					$count += $this->recomputePageSubtreeInternal((int) $pid, $siteId);
				}
			});
			$this->cacheManager?->invalidate(DbObject::class);
			if (null !== $this->renderedFragmentCache) {
				$this->renderedFragmentCache->invalidateTags([RenderedFragmentCache::CMS_DEPENDENCY_TAG]);
			}
			if (null !== $this->cacheTagInvalidator && $siteId > 0) {
				$this->cacheTagInvalidator->invalidate($siteId, [($this->cacheTag ?? new CacheTag(''))->site($siteId)], highPriority: true);
			}

			return $count;
		}

		// Rebuild all sites' page trees
		/** @var list<array{id: int|string, site_id: int|string}> $allRoots */
		$allRoots = $this->connection->fetchAllAssociative(
			sprintf("SELECT id, site_id FROM %s WHERE type = 'page' AND page_parent_id IS NULL", $objectLookup),
		);
		// Rebuild all DAM folder trees
		/** @var list<int|string> $folderRoots */
		$folderRoots = $this->connection->fetchFirstColumn(
			sprintf("SELECT id FROM %s WHERE type = 'digitalassetfolder' AND folder_parent_id IS NULL", $objectLookup),
		);

		$this->connection->transactional(function () use ($allRoots, $folderRoots, &$count): void {
			foreach ($allRoots as $row) {
				$count += $this->recomputePageSubtreeInternal((int) $row['id'], (int) $row['site_id']);
			}
			foreach ($folderRoots as $fid) {
				$count += $this->recomputeFolderSubtreeInternal((int) $fid);
			}
		});

		return $count;
	}

	private function recomputePageSubtreeInternal(int $rootPageId, int $siteId): int
	{
		$objectLookup = $this->tableNames->resolve('object_lookup');
		$site = $siteId > 0 ? $this->sites->find($siteId, null, null, ['filterBySite' => false]) : null;
		$siteConfig = IntranetSiteConfig::fromSite($site instanceof Site ? $site : null);

		// Batch-load the site's page hierarchy and explicit rules in 3 queries (eliminating O(5N) N+1 SQL).
		/** @var list<array{id: int|string, page_parent_id: int|string|null}> $pageRows */
		$pageRows = $this->connection->fetchAllAssociative(
			sprintf("SELECT id, page_parent_id FROM %s WHERE type = 'page' AND site_id = :siteId", $objectLookup),
			['siteId' => $siteId],
		);
		$parentById = [];
		$childrenByParent = [];
		foreach ($pageRows as $row) {
			$id = (int) $row['id'];
			$pid = null !== $row['page_parent_id'] ? (int) $row['page_parent_id'] : null;
			$parentById[$id] = $pid;
			if (null !== $pid) {
				$childrenByParent[$pid][] = $id;
			}
		}

		$rulesByObject = $this->fetchAllExplicitRulesForScope('page', $siteId);

		// Resolve inherited baseline from ancestors above $rootPageId in memory.
		$parentEffective = $this->resolveAncestorEffectiveInMemory(
			$rootPageId,
			$parentById,
			$rulesByObject,
			[
				'mode' => $siteConfig->defaultAccessMode,
				'inheritedFrom' => null,
				'groups' => IntranetSiteConfig::MODE_RESTRICTED === $siteConfig->defaultAccessMode ? $siteConfig->defaultAllowedGroupIds : [],
				'revision' => 1,
			],
			PagePathManager::MAX_DEPTH + 2,
		);

		$count = 0;
		$queue = [[$rootPageId, $parentEffective, 0]];
		$visited = [];

		while ([] !== $queue) {
			[$pageId, $inherited, $depth] = array_shift($queue);
			if (isset($visited[$pageId]) || $depth > PagePathManager::MAX_DEPTH + 2) {
				continue;
			}
			$visited[$pageId] = true;

			$rule = $rulesByObject[$pageId] ?? null;
			if (null !== $rule && self::MODE_INHERIT !== $rule['mode']) {
				$effective = [
					'mode' => $rule['mode'],
					'inheritedFrom' => null,
					'groups' => $rule['groups'],
					'revision' => $rule['revision'],
				];
				$childInherited = $effective;
				$childInherited['inheritedFrom'] = $pageId;
			} else {
				$effective = $inherited;
				$childInherited = $inherited;
			}

			$this->upsertEffectiveAccess($pageId, 'page', $siteId, $effective);
			++$count;

			foreach ($childrenByParent[$pageId] ?? [] as $childId) {
				$queue[] = [$childId, $childInherited, $depth + 1];
			}
		}

		return $count;
	}

	private function recomputeFolderSubtreeInternal(int $rootFolderId): int
	{
		$objectLookup = $this->tableNames->resolve('object_lookup');

		/** @var list<array{id: int|string, folder_parent_id: int|string|null}> $folderRows */
		$folderRows = $this->connection->fetchAllAssociative(
			sprintf("SELECT id, folder_parent_id FROM %s WHERE type = 'digitalassetfolder'", $objectLookup),
		);
		$parentById = [];
		$childrenByParent = [];
		foreach ($folderRows as $row) {
			$id = (int) $row['id'];
			$pid = null !== $row['folder_parent_id'] ? (int) $row['folder_parent_id'] : null;
			$parentById[$id] = $pid;
			if (null !== $pid) {
				$childrenByParent[$pid][] = $id;
			}
		}

		$rulesByObject = $this->fetchAllExplicitRulesForScope('digitalassetfolder', 0);

		$parentEffective = $this->resolveAncestorEffectiveInMemory(
			$rootFolderId,
			$parentById,
			$rulesByObject,
			[
				'mode' => self::MODE_INHERIT,
				'inheritedFrom' => null,
				'groups' => [],
				'revision' => 1,
			],
			32,
		);

		$count = 0;
		$queue = [[$rootFolderId, $parentEffective, 0]];
		$visited = [];

		while ([] !== $queue) {
			[$folderId, $inherited, $depth] = array_shift($queue);
			if (isset($visited[$folderId]) || $depth > 32) {
				continue;
			}
			$visited[$folderId] = true;

			$rule = $rulesByObject[$folderId] ?? null;
			if (null !== $rule && self::MODE_INHERIT !== $rule['mode']) {
				$effective = [
					'mode' => $rule['mode'],
					'inheritedFrom' => null,
					'groups' => $rule['groups'],
					'revision' => $rule['revision'],
				];
				$childInherited = $effective;
				$childInherited['inheritedFrom'] = $folderId;
			} else {
				$effective = $inherited;
				$childInherited = $inherited;
			}

			$this->upsertEffectiveAccess($folderId, 'digitalassetfolder', 0, $effective);
			++$count;

			foreach ($childrenByParent[$folderId] ?? [] as $childId) {
				$queue[] = [$childId, $childInherited, $depth + 1];
			}
		}

		return $count;
	}

	/**
	 * @return array<int, array{mode: string, groups: list<int>, revision: int}>
	 */
	private function fetchAllExplicitRulesForScope(string $objectType, int $siteId): array
	{
		$rulesTable = $this->tableNames->resolve('section_access_rules');
		$ruleGroupsTable = $this->tableNames->resolve('section_access_rule_groups');

		/** @var list<array{object_id: int|string, access_mode: string, rule_revision: int|string}> $ruleRows */
		$ruleRows = $this->connection->fetchAllAssociative(
			sprintf('SELECT object_id, access_mode, rule_revision FROM %s WHERE object_type = :type AND site_id = :siteId', $rulesTable),
			['type' => $objectType, 'siteId' => $siteId],
		);
		if ([] === $ruleRows) {
			return [];
		}

		$rules = [];
		$ruleIds = [];
		foreach ($ruleRows as $row) {
			$oid = (int) $row['object_id'];
			$ruleIds[] = $oid;
			$rules[$oid] = [
				'mode' => $row['access_mode'],
				'groups' => [],
				'revision' => (int) $row['rule_revision'],
			];
		}

		/** @var list<array{object_id: int|string, group_id: int|string}> $groupRows */
		$groupRows = $this->connection->fetchAllAssociative(
			sprintf('SELECT object_id, group_id FROM %s WHERE object_id IN (:ids) ORDER BY group_id ASC', $ruleGroupsTable),
			['ids' => $ruleIds],
			['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
		);
		foreach ($groupRows as $gRow) {
			$oid = (int) $gRow['object_id'];
			if (isset($rules[$oid])) {
				$rules[$oid]['groups'][] = (int) $gRow['group_id'];
			}
		}

		return $rules;
	}

	/**
	 * @param array<int, ?int>                                                           $parentById
	 * @param array<int, array{mode: string, groups: list<int>, revision: int}>          $rulesByObject
	 * @param array{mode: string, inheritedFrom: ?int, groups: list<int>, revision: int} $defaultEffective
	 *
	 * @return array{mode: string, inheritedFrom: ?int, groups: list<int>, revision: int}
	 */
	private function resolveAncestorEffectiveInMemory(
		int $objectId,
		array $parentById,
		array $rulesByObject,
		array $defaultEffective,
		int $maxDepth,
	): array {
		$cursor = $parentById[$objectId] ?? null;
		$visited = [$objectId => true];
		$depth = 0;

		while (null !== $cursor && !isset($visited[$cursor]) && $depth <= $maxDepth) {
			$visited[$cursor] = true;
			++$depth;

			$rule = $rulesByObject[$cursor] ?? null;
			if (null !== $rule && self::MODE_INHERIT !== $rule['mode']) {
				return [
					'mode' => $rule['mode'],
					'inheritedFrom' => $cursor,
					'groups' => $rule['groups'],
					'revision' => $rule['revision'],
				];
			}

			$cursor = $parentById[$cursor] ?? null;
		}

		return $defaultEffective;
	}

	/**
	 * @param array{mode: string, inheritedFrom: ?int, groups: list<int>, revision: int} $effective
	 */
	private function upsertEffectiveAccess(int $objectId, string $objectType, int $siteId, array $effective): void
	{
		$effectiveTable = $this->tableNames->resolve('section_effective_access');
		$effectiveGroupsTable = $this->tableNames->resolve('section_effective_access_groups');

		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (object_id, object_type, site_id, effective_mode, inherited_from_object_id, effective_revision)
				VALUES (:objectId, :objectType, :siteId, :mode, :inheritedFrom, :revision)
				ON CONFLICT (object_id) DO UPDATE SET
					site_id = EXCLUDED.site_id,
					effective_mode = EXCLUDED.effective_mode,
					inherited_from_object_id = EXCLUDED.inherited_from_object_id,
					effective_revision = EXCLUDED.effective_revision',
				$effectiveTable,
			),
			[
				'objectId' => $objectId,
				'objectType' => $objectType,
				'siteId' => $siteId,
				'mode' => $effective['mode'],
				'inheritedFrom' => $effective['inheritedFrom'],
				'revision' => $effective['revision'],
			],
		);

		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE object_id = :objectId', $effectiveGroupsTable),
			['objectId' => $objectId],
		);

		if (self::MODE_RESTRICTED === $effective['mode']) {
			foreach ($effective['groups'] as $groupId) {
				$this->connection->executeStatement(
					sprintf('INSERT INTO %s (object_id, group_id) VALUES (:objectId, :groupId) ON CONFLICT DO NOTHING', $effectiveGroupsTable),
					['objectId' => $objectId, 'groupId' => $groupId],
				);
			}
		}
	}

	private function resolveObjectType(DbObject $target): string
	{
		if ($target instanceof Page) {
			return 'page';
		}
		if ($target instanceof DigitalAssetFolder) {
			return 'digitalassetfolder';
		}

		throw new \InvalidArgumentException(sprintf('Section access rules are only supported on Page and DigitalAssetFolder, got %s.', $target::class));
	}

	/**
	 * @param list<int> $groupIds
	 *
	 * @return list<int>
	 */
	private function validateAllowedGroups(DbObject $target, string $objectType, array $groupIds): array
	{
		$cleanIds = array_values(array_unique(array_filter($groupIds, static fn (int $id): bool => $id > 0)));
		if ([] === $cleanIds) {
			return [];
		}

		$groups = $this->userGroups->findBy(['id' => $cleanIds], null, null, null, ['filterBySite' => false]);
		$byId = [];
		foreach ($groups as $g) {
			if (null !== $g->getId()) {
				$byId[(int) $g->getId()] = $g;
			}
		}

		$exclusiveFolderSiteId = null;
		if ('digitalassetfolder' === $objectType && $target instanceof DigitalAssetFolder) {
			$accessSites = $target->getAccessSites();
			if (1 === $accessSites->count()) {
				$onlySite = $accessSites->first();
				$exclusiveFolderSiteId = $onlySite instanceof Site && null !== $onlySite->getId() ? (int) $onlySite->getId() : null;
			}
		}

		$validated = [];
		foreach ($cleanIds as $gid) {
			if (!isset($byId[$gid])) {
				throw new \InvalidArgumentException(sprintf('User group #%d does not exist.', $gid));
			}
			$groupSiteId = (int) $byId[$gid]->getSiteId();
			if ('page' === $objectType) {
				$pageSiteId = (int) $target->getSiteId();
				if (0 !== $groupSiteId && $groupSiteId !== $pageSiteId) {
					throw new \InvalidArgumentException(sprintf('User group #%d belongs to another site.', $gid));
				}
			} elseif ('digitalassetfolder' === $objectType) {
				if (0 !== $groupSiteId && $groupSiteId !== $exclusiveFolderSiteId) {
					throw new \InvalidArgumentException(sprintf('Shared DAM folder cannot attach site-scoped user group #%d.', $gid));
				}
			}
			$validated[] = $gid;
		}

		sort($validated);

		return $validated;
	}
}
