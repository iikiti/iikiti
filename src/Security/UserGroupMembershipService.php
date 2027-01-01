<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\UserGroup;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Manages normalized user-to-group memberships in `user_group_memberships`
 * with provenance tracking (`manual` vs `sso:<provider_id>`).
 */
class UserGroupMembershipService implements ResetInterface
{
	public const string SOURCE_MANUAL = 'manual';
	public const string SOURCE_SSO_PREFIX = 'sso:';
	public const string SOURCE_SCIM_PREFIX = 'scim:';
	public const string SOURCE_SUBSCRIPTION_PREFIX = 'subscription:';
	public const string SOURCE_ACCOUNT_TYPE_PREFIX = 'account_type:';
	public const string SOURCE_B2B_PREFIX = 'b2b:';
	public const string SOURCE_LOYALTY_PREFIX = 'loyalty:';
	private const string SOURCE_KEY_PATTERN = '/^(manual|sso:\d+|scim:\d+|subscription:\d+|account_type:\d+|b2b:\d+|loyalty:\d+)$/';

	/** @var array<int, list<int>> */
	private array $userGroupsCache = [];

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	public static function ssoSourceKey(int $providerId): string
	{
		return self::SOURCE_SSO_PREFIX.$providerId;
	}

	public static function scimSourceKey(int $clientId): string
	{
		return self::SOURCE_SCIM_PREFIX.$clientId;
	}

	public static function subscriptionSourceKey(int $siteId): string
	{
		return self::SOURCE_SUBSCRIPTION_PREFIX.$siteId;
	}

	public static function accountTypeSourceKey(int $accountTypeId): string
	{
		return self::SOURCE_ACCOUNT_TYPE_PREFIX.$accountTypeId;
	}

	public static function b2bCompanySourceKey(int $companyId): string
	{
		return self::SOURCE_B2B_PREFIX.$companyId;
	}

	public static function loyaltySourceKey(int $siteId): string
	{
		return self::SOURCE_LOYALTY_PREFIX.$siteId;
	}

	public static function assertValidSourceKey(string $sourceKey): void
	{
		if (strlen($sourceKey) > 64 || 1 !== preg_match(self::SOURCE_KEY_PATTERN, $sourceKey)) {
			throw new \InvalidArgumentException(sprintf('Invalid membership source key "%s".', $sourceKey));
		}
	}

	/**
	 * @return list<int>
	 */
	public function getMemberIdsForGroup(int $groupId): array
	{
		if ($groupId <= 0) {
			return [];
		}

		$table = $this->tableNames->resolve('user_group_memberships');
		/** @var list<int|string> $rows */
		$rows = $this->connection->fetchFirstColumn(
			sprintf('SELECT DISTINCT user_id FROM %s WHERE group_id = :groupId ORDER BY user_id ASC', $table),
			['groupId' => $groupId],
		);

		return array_map(static fn (int|string $id): int => (int) $id, $rows);
	}

	/**
	 * @return list<int>
	 */
	public function getEffectiveGroupIdsForUser(int $userId): array
	{
		if (isset($this->userGroupsCache[$userId])) {
			return $this->userGroupsCache[$userId];
		}

		$table = $this->tableNames->resolve('user_group_memberships');
		/** @var list<int|string> $rows */
		$rows = $this->connection->fetchFirstColumn(
			sprintf('SELECT DISTINCT group_id FROM %s WHERE user_id = :userId ORDER BY group_id ASC', $table),
			['userId' => $userId],
		);

		$groupIds = array_map(static fn (int|string $id): int => (int) $id, $rows);
		$this->userGroupsCache[$userId] = $groupIds;

		return $groupIds;
	}

	/**
	 * Returns all group memberships for a user along with their provenance
	 * sources (`manual`, `sso:*`, `scim:*`, etc.) in a single read-only query.
	 *
	 * @return list<array{groupId: int, sources: list<string>, joinedAt: string}>
	 */
	public function getMembershipsWithSourcesForUser(int $userId): array
	{
		if ($userId <= 0) {
			return [];
		}

		$table = $this->tableNames->resolve('user_group_memberships');
		/** @var list<array{group_id: int|string, sources_json: string, joined_at: string}> $rows */
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT group_id,
					json_agg(DISTINCT source_key ORDER BY source_key)::text AS sources_json,
					MIN(created_at)::text AS joined_at
				FROM %s
				WHERE user_id = :userId
				GROUP BY group_id
				ORDER BY group_id ASC',
				$table,
			),
			['userId' => $userId],
		);

		$result = [];
		foreach ($rows as $row) {
			$decoded = json_decode($row['sources_json'], true);
			/** @var list<string> $sources */
			$sources = \is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
			$result[] = [
				'groupId' => (int) $row['group_id'],
				'sources' => $sources,
				'joinedAt' => $row['joined_at'],
			];
		}

		return $result;
	}

	public function getGroupSetHashForUser(int $userId): string
	{
		$groupIds = $this->getEffectiveGroupIdsForUser($userId);
		if ([] === $groupIds) {
			return 'none';
		}

		return substr(hash('sha256', implode(',', $groupIds)), 0, 16);
	}

	/**
	 * @param list<int> $groupIds
	 *
	 * @return array<int, int>
	 */
	public function getMemberCountsForGroups(array $groupIds): array
	{
		if ([] === $groupIds) {
			return [];
		}

		$table = $this->tableNames->resolve('user_group_memberships');
		/** @var list<array{group_id: int|string, member_count: int|string}> $rows */
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT group_id, COUNT(DISTINCT user_id) AS member_count FROM %s WHERE group_id IN (:groupIds) GROUP BY group_id', $table),
			['groupIds' => array_values(array_unique($groupIds))],
			['groupIds' => ArrayParameterType::INTEGER],
		);

		$counts = [];
		foreach ($groupIds as $id) {
			$counts[$id] = 0;
		}
		foreach ($rows as $row) {
			$counts[(int) $row['group_id']] = (int) $row['member_count'];
		}

		return $counts;
	}

	/**
	 * @return array{items: list<array{userId: int, username: ?string, sources: list<string>, joinedAt: string}>, total: int, page: int, itemsPerPage: int}
	 */
	public function listMembers(UserGroup $group, int $page = 1, int $itemsPerPage = 25, ?string $search = null, ?int $restrictToSiteId = null): array
	{
		$groupId = (int) ($group->getId() ?? 0);
		$page = max(1, $page);
		$itemsPerPage = max(1, min(100, $itemsPerPage));
		$offset = ($page - 1) * $itemsPerPage;

		$membershipsTable = $this->tableNames->resolve('user_group_memberships');
		$propsTable = $this->tableNames->resolve('object_properties');
		$objectsTable = $this->tableNames->resolve('objects');

		$whereSearch = '';
		$params = ['groupId' => $groupId];
		if (null !== $restrictToSiteId && $restrictToSiteId > 0) {
			$whereSearch .= sprintf(
				' AND EXISTS (SELECT 1 FROM %s uo WHERE uo.id = m.user_id AND uo.site_id = :restrictSiteId)',
				$objectsTable,
			);
			$params['restrictSiteId'] = $restrictToSiteId;
		}
		if (null !== $search && '' !== trim($search)) {
			$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], strtolower(trim($search)));
			$whereSearch .= ' AND LOWER(COALESCE(up.value #>> \'{}\', \'\')) LIKE :search';
			$params['search'] = '%'.$escaped.'%';
		}

		$total = (int) $this->connection->fetchOne(
			sprintf(
				"SELECT COUNT(DISTINCT m.user_id)
				FROM %s m
				LEFT JOIN %s up ON up.object_id = m.user_id AND up.name = 'username'
				WHERE m.group_id = :groupId%s",
				$membershipsTable,
				$propsTable,
				$whereSearch,
			),
			$params,
		);

		/** @var list<array{user_id: int|string, username: ?string, sources_json: string, joined_at: string}> $rows */
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT m.user_id,
					MAX(up.value #>> '{}') AS username,
					json_agg(DISTINCT m.source_key ORDER BY m.source_key)::text AS sources_json,
					MIN(m.created_at)::text AS joined_at
				FROM %s m
				LEFT JOIN %s up ON up.object_id = m.user_id AND up.name = 'username'
				WHERE m.group_id = :groupId%s
				GROUP BY m.user_id
				ORDER BY m.user_id ASC
				LIMIT %d OFFSET %d",
				$membershipsTable,
				$propsTable,
				$whereSearch,
				$itemsPerPage,
				$offset,
			),
			$params,
		);

		$items = [];
		foreach ($rows as $row) {
			$decodedSources = json_decode($row['sources_json'], true);
			/** @var list<string> $sources */
			$sources = \is_array($decodedSources) ? array_values(array_filter($decodedSources, 'is_string')) : [];
			$items[] = [
				'userId' => (int) $row['user_id'],
				'username' => $row['username'],
				'sources' => $sources,
				'joinedAt' => $row['joined_at'],
			];
		}

		return [
			'items' => $items,
			'total' => $total,
			'page' => $page,
			'itemsPerPage' => $itemsPerPage,
		];
	}

	/**
	 * @param list<int> $userIds
	 */
	public function addManualMembers(UserGroup $group, array $userIds): int
	{
		$groupId = (int) ($group->getId() ?? 0);
		if ($groupId <= 0 || [] === $userIds) {
			return 0;
		}

		$table = $this->tableNames->resolve('user_group_memberships');
		$added = 0;

		foreach (array_values(array_unique($userIds)) as $userId) {
			if ($userId <= 0) {
				continue;
			}
			$affected = $this->connection->executeStatement(
				sprintf(
					'INSERT INTO %s (group_id, user_id, source_key, created_at) VALUES (:groupId, :userId, :sourceKey, NOW()) ON CONFLICT (group_id, user_id, source_key) DO NOTHING',
					$table,
				),
				[
					'groupId' => $groupId,
					'userId' => $userId,
					'sourceKey' => self::SOURCE_MANUAL,
				],
			);
			if ($affected > 0) {
				++$added;
				unset($this->userGroupsCache[$userId]);
				$this->auditRecorder?->record(
					summary: sprintf('Added user #%d to group #%d', $userId, $groupId),
					action: 'joined_group',
					objectType: 'UserGroup',
					objectId: $groupId,
					details: [
						'user_id' => $userId,
						'source' => self::SOURCE_MANUAL,
					],
				);
			}
		}

		return $added;
	}

	/**
	 * Removes the manual membership for a user from a group.
	 *
	 * @return array{removed: bool, retainedViaSso: bool, retainedViaOtherSource: bool}
	 */
	public function removeManualMember(UserGroup $group, int $userId): array
	{
		$groupId = (int) ($group->getId() ?? 0);
		if ($groupId <= 0 || $userId <= 0) {
			return ['removed' => false, 'retainedViaSso' => false, 'retainedViaOtherSource' => false];
		}

		$table = $this->tableNames->resolve('user_group_memberships');
		$affected = $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE group_id = :groupId AND user_id = :userId AND source_key = :sourceKey', $table),
			[
				'groupId' => $groupId,
				'userId' => $userId,
				'sourceKey' => self::SOURCE_MANUAL,
			],
		);

		unset($this->userGroupsCache[$userId]);

		if ($affected > 0) {
			$this->auditRecorder?->record(
				summary: sprintf('Removed user #%d from group #%d', $userId, $groupId),
				action: 'left_group',
				objectType: 'UserGroup',
				objectId: $groupId,
				details: [
					'user_id' => $userId,
					'source' => self::SOURCE_MANUAL,
				],
			);
		}

		$remaining = (int) $this->connection->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s WHERE group_id = :groupId AND user_id = :userId', $table),
			['groupId' => $groupId, 'userId' => $userId],
		);

		return [
			'removed' => $affected > 0,
			'retainedViaSso' => $remaining > 0,
			'retainedViaOtherSource' => $remaining > 0,
		];
	}

	/**
	 * Reconciles SSO-managed group memberships for a user and provider without
	 * touching manual memberships or memberships managed by other providers.
	 *
	 * @param list<int> $desiredGroupIds
	 *
	 * @return array{added: list<int>, removed: list<int>}
	 */
	public function reconcileProviderMemberships(int $providerId, int $userId, array $desiredGroupIds): array
	{
		return $this->reconcileSourceMemberships(self::ssoSourceKey($providerId), $userId, $desiredGroupIds);
	}

	/**
	 * Reconciles memberships owned by a specific provenance source for a user.
	 *
	 * @param list<int> $desiredGroupIds
	 *
	 * @return array{added: list<int>, removed: list<int>}
	 */
	public function reconcileSourceMemberships(
		string $sourceKey,
		int $userId,
		array $desiredGroupIds,
		?string $actorType = null,
		?int $siteId = null,
	): array {
		self::assertValidSourceKey($sourceKey);
		$desired = array_values(array_unique(array_filter($desiredGroupIds, static fn (int $id): bool => $id > 0)));
		sort($desired);

		$table = $this->tableNames->resolve('user_group_memberships');

		/** @var array{added: list<int>, removed: list<int>} $result */
		$result = $this->connection->transactional(function () use ($table, $userId, $sourceKey, $desired): array {
			/** @var list<int|string> $currentRaw */
			$currentRaw = $this->connection->fetchFirstColumn(
				sprintf('SELECT group_id FROM %s WHERE user_id = :userId AND source_key = :sourceKey', $table),
				['userId' => $userId, 'sourceKey' => $sourceKey],
			);
			$current = array_map(static fn (int|string $id): int => (int) $id, $currentRaw);

			$toAdd = array_values(array_diff($desired, $current));
			$toRemove = array_values(array_diff($current, $desired));

			if ([] !== $toAdd) {
				$objectsTable = $this->tableNames->resolve('objects');
				$propsTable = $this->tableNames->resolve('object_properties');
				/** @var list<array{id: int|string, site_id: int|string}> $protectedRows */
				$protectedRows = $this->connection->fetchAllAssociative(
					sprintf(
						"SELECT DISTINCT o.id, o.site_id FROM %s o INNER JOIN %s p ON p.object_id = o.id WHERE o.id IN (:groupIds) AND p.name IN ('is_system', 'is_hidden') AND LOWER(COALESCE(p.value::text, '')) IN ('1', 'true', '\"1\"', '\"true\"')",
						$objectsTable,
						$propsTable,
					),
					['groupIds' => $toAdd],
					['groupIds' => ArrayParameterType::INTEGER],
				);
				if ([] !== $protectedRows) {
					throw new \InvalidArgumentException('System or hidden user groups cannot be modified by automated provisioning.');
				}
			}

			foreach ($toAdd as $groupId) {
				$this->connection->executeStatement(
					sprintf(
						'INSERT INTO %s (group_id, user_id, source_key, created_at) VALUES (:groupId, :userId, :sourceKey, NOW()) ON CONFLICT (group_id, user_id, source_key) DO NOTHING',
						$table,
					),
					['groupId' => $groupId, 'userId' => $userId, 'sourceKey' => $sourceKey],
				);
			}

			if ([] !== $toRemove) {
				$this->connection->executeStatement(
					sprintf('DELETE FROM %s WHERE user_id = :userId AND source_key = :sourceKey AND group_id IN (:groupIds)', $table),
					['userId' => $userId, 'sourceKey' => $sourceKey, 'groupIds' => $toRemove],
					['groupIds' => ArrayParameterType::INTEGER],
				);
			}

			return ['added' => $toAdd, 'removed' => $toRemove];
		});

		unset($this->userGroupsCache[$userId]);

		if ([] !== $result['added']) {
			$this->auditRecorder?->record(
				summary: sprintf('Source "%s" added user #%d to %d group(s)', $sourceKey, $userId, count($result['added'])),
				action: 'joined_group',
				objectType: 'UserGroup',
				details: [
					'user_id' => $userId,
					'source' => $sourceKey,
					'group_ids' => $result['added'],
				],
				actorType: $actorType ?? 'user',
				siteId: $siteId,
			);
		}
		if ([] !== $result['removed']) {
			$this->auditRecorder?->record(
				summary: sprintf('Source "%s" removed user #%d from %d group(s)', $sourceKey, $userId, count($result['removed'])),
				action: 'left_group',
				objectType: 'UserGroup',
				details: [
					'user_id' => $userId,
					'source' => $sourceKey,
					'group_ids' => $result['removed'],
				],
				actorType: $actorType ?? 'user',
				siteId: $siteId,
			);
		}

		return $result;
	}

	/**
	 * Adds members to a group under a provenance source, enforcing system/hidden
	 * and site-scope guardrails in core.
	 *
	 * @param list<int> $userIds
	 */
	public function addSourceMembers(
		string $sourceKey,
		UserGroup $group,
		array $userIds,
		?int $expectedSiteId = null,
		?string $actorType = null,
	): int {
		self::assertValidSourceKey($sourceKey);
		$this->assertGroupMutableForSource($group, $expectedSiteId);

		$groupId = (int) ($group->getId() ?? 0);
		$ids = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
		if ($groupId <= 0 || [] === $ids) {
			return 0;
		}

		$table = $this->tableNames->resolve('user_group_memberships');
		$added = 0;
		foreach ($ids as $userId) {
			$affected = (int) $this->connection->executeStatement(
				sprintf(
					'INSERT INTO %s (group_id, user_id, source_key, created_at) VALUES (:groupId, :userId, :sourceKey, NOW()) ON CONFLICT (group_id, user_id, source_key) DO NOTHING',
					$table,
				),
				['groupId' => $groupId, 'userId' => $userId, 'sourceKey' => $sourceKey],
			);
			if ($affected > 0) {
				++$added;
				unset($this->userGroupsCache[$userId]);
			}
		}

		if ($added > 0) {
			$groupSiteId = (int) $group->getSiteId();
			$this->auditRecorder?->record(
				summary: sprintf('Source "%s" added %d member(s) to group #%d', $sourceKey, $added, $groupId),
				action: 'joined_group',
				objectType: 'UserGroup',
				objectId: $groupId,
				details: ['source' => $sourceKey, 'user_ids' => $ids, 'added_count' => $added],
				actorType: $actorType ?? 'user',
				siteId: $groupSiteId > 0 ? $groupSiteId : null,
			);
		}

		return $added;
	}

	/**
	 * Removes members from a group under a provenance source.
	 *
	 * @param list<int> $userIds
	 */
	public function removeSourceMembers(
		string $sourceKey,
		UserGroup $group,
		array $userIds,
		?int $expectedSiteId = null,
		?string $actorType = null,
	): int {
		self::assertValidSourceKey($sourceKey);
		$this->assertGroupMutableForSource($group, $expectedSiteId);

		$groupId = (int) ($group->getId() ?? 0);
		$ids = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
		if ($groupId <= 0 || [] === $ids) {
			return 0;
		}

		$table = $this->tableNames->resolve('user_group_memberships');
		$removed = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE group_id = :groupId AND source_key = :sourceKey AND user_id IN (:userIds)', $table),
			['groupId' => $groupId, 'sourceKey' => $sourceKey, 'userIds' => $ids],
			['userIds' => ArrayParameterType::INTEGER],
		);

		foreach ($ids as $userId) {
			unset($this->userGroupsCache[$userId]);
		}

		if ($removed > 0) {
			$groupSiteId = (int) $group->getSiteId();
			$this->auditRecorder?->record(
				summary: sprintf('Source "%s" removed %d member(s) from group #%d', $sourceKey, $removed, $groupId),
				action: 'left_group',
				objectType: 'UserGroup',
				objectId: $groupId,
				details: ['source' => $sourceKey, 'user_ids' => $ids, 'removed_count' => $removed],
				actorType: $actorType ?? 'user',
				siteId: $groupSiteId > 0 ? $groupSiteId : null,
			);
		}

		return $removed;
	}

	/**
	 * Replaces the full member set of a group for a given provenance source.
	 *
	 * @param list<int> $userIds
	 *
	 * @return array{added: list<int>, removed: list<int>}
	 */
	public function setSourceMembers(
		string $sourceKey,
		UserGroup $group,
		array $userIds,
		?int $expectedSiteId = null,
		?string $actorType = null,
	): array {
		self::assertValidSourceKey($sourceKey);
		$this->assertGroupMutableForSource($group, $expectedSiteId);

		$groupId = (int) ($group->getId() ?? 0);
		if ($groupId <= 0) {
			return ['added' => [], 'removed' => []];
		}

		$desired = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
		sort($desired);

		$table = $this->tableNames->resolve('user_group_memberships');
		/** @var list<int|string> $currentRaw */
		$currentRaw = $this->connection->fetchFirstColumn(
			sprintf('SELECT user_id FROM %s WHERE group_id = :groupId AND source_key = :sourceKey', $table),
			['groupId' => $groupId, 'sourceKey' => $sourceKey],
		);
		$current = array_map(static fn (int|string $id): int => (int) $id, $currentRaw);

		$toAdd = array_values(array_diff($desired, $current));
		$toRemove = array_values(array_diff($current, $desired));

		if ([] !== $toAdd) {
			$this->addSourceMembers($sourceKey, $group, $toAdd, $expectedSiteId, $actorType);
		}
		if ([] !== $toRemove) {
			$this->removeSourceMembers($sourceKey, $group, $toRemove, $expectedSiteId, $actorType);
		}

		return ['added' => $toAdd, 'removed' => $toRemove];
	}

	/**
	 * Purges all SSO-managed memberships owned by a deleted SSO provider.
	 */
	public function removeAllForProvider(int $providerId): int
	{
		if ($providerId <= 0) {
			return 0;
		}

		return $this->removeAllForSource(self::ssoSourceKey($providerId));
	}

	/**
	 * Purges all memberships owned by a provenance source (optionally scoped to one user).
	 */
	public function removeAllForSource(
		string $sourceKey,
		?int $userId = null,
		?string $actorType = null,
		?int $siteId = null,
	): int {
		self::assertValidSourceKey($sourceKey);
		$table = $this->tableNames->resolve('user_group_memberships');

		if (null !== $userId && $userId > 0) {
			$affected = (int) $this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE source_key = :sourceKey AND user_id = :userId', $table),
				['sourceKey' => $sourceKey, 'userId' => $userId],
			);
			unset($this->userGroupsCache[$userId]);
		} else {
			$affected = (int) $this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE source_key = :sourceKey', $table),
				['sourceKey' => $sourceKey],
			);
			$this->userGroupsCache = [];
		}

		if ($affected > 0) {
			$this->auditRecorder?->record(
				summary: sprintf('Purged %d group membership(s) for source "%s"', $affected, $sourceKey),
				action: 'left_group',
				objectType: 'UserGroup',
				details: [
					'source' => $sourceKey,
					'user_id' => $userId,
					'removed_count' => $affected,
				],
				actorType: $actorType ?? 'user',
				siteId: $siteId,
			);
		}

		return $affected;
	}

	private function assertGroupMutableForSource(UserGroup $group, ?int $expectedSiteId): void
	{
		if ($group->isSystem() || $group->isHidden()) {
			throw new \InvalidArgumentException('System or hidden user groups cannot be modified by automated provisioning.');
		}
		if (null !== $expectedSiteId && (int) $group->getSiteId() !== $expectedSiteId) {
			throw new \InvalidArgumentException(sprintf('User group #%d belongs to site %d and cannot be modified from site scope %d.', (int) ($group->getId() ?? 0), (int) $group->getSiteId(), $expectedSiteId));
		}
	}

	public function reset(): void
	{
		$this->userGroupsCache = [];
	}
}
