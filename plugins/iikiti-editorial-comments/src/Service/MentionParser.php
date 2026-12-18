<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\Extension\EditorialComments\Security\EditorialCommentAccessPolicy;

final readonly class MentionParser
{
	public const int MAX_MENTIONS_PER_COMMENT = 20;

	public function __construct(
		private UserRepository $users,
		private EditorialCommentAccessPolicy $accessPolicy,
		private ?Connection $connection = null,
		private ?DatabaseTableNameResolver $tableNames = null,
	) {
	}

	/**
	 * Extracts unique normalized `@username` tokens from plain-text comment body.
	 *
	 * @return list<string>
	 */
	public function extractUsernames(string $body): array
	{
		if ('' === $body || !str_contains($body, '@')) {
			return [];
		}

		$matches = [];
		preg_match_all('/(?<![a-zA-Z0-9._-])@([a-zA-Z0-9._-]{2,64})/', $body, $matches);
		$unique = [];
		foreach ($matches[1] as $rawUsername) {
			$normalized = strtolower(trim($rawUsername, '.,;:!?'));
			if ('' === $normalized || isset($unique[$normalized])) {
				continue;
			}
			$unique[$normalized] = $normalized;
			if (count($unique) >= self::MAX_MENTIONS_PER_COMMENT) {
				break;
			}
		}

		return array_values($unique);
	}

	/**
	 * Resolves extracted `@username` tokens strictly to active editorial users
	 * registered to `$site` (or global admins), preventing cross-tenant enumeration
	 * and privilege escalation to non-editorial members.
	 *
	 * @return list<User>
	 */
	public function resolveSiteUsers(string $body, Site $site): array
	{
		$usernames = $this->extractUsernames($body);
		if ([] === $usernames) {
			return [];
		}
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return [];
		}

		$candidates = $this->loadCandidateUsers($usernames);
		$wanted = array_fill_keys($usernames, true);
		$resolved = [];
		foreach ($candidates as $user) {
			$userId = (int) ($user->getId() ?? 0);
			if ($userId <= 0 || isset($resolved[$userId])) {
				continue;
			}
			$username = strtolower(trim($user->getUsername() ?? ''));
			if ('' === $username || !isset($wanted[$username])) {
				continue;
			}
			if (!$this->accessPolicy->isMentionableEditorialUser($user, $site)) {
				continue;
			}
			$resolved[$userId] = $user;
		}

		return array_values($resolved);
	}

	/**
	 * @param list<string> $usernames
	 *
	 * @return list<User>
	 */
	private function loadCandidateUsers(array $usernames): array
	{
		if (null !== $this->connection && null !== $this->tableNames) {
			$objectsTable = $this->tableNames->resolve('objects');
			$propsTable = $this->tableNames->resolve('object_properties');
			$ids = $this->connection->fetchFirstColumn(
				sprintf(
					"SELECT DISTINCT o.id
					 FROM %s o
					 INNER JOIN %s p ON p.object_id = o.id AND p.name = 'username'
					 WHERE o.type = 'user' AND LOWER(p.value) IN (:usernames)
					 LIMIT :maxRows",
					$objectsTable,
					$propsTable,
				),
				[
					'usernames' => $usernames,
					'maxRows' => self::MAX_MENTIONS_PER_COMMENT * 5,
				],
				[
					'usernames' => ArrayParameterType::STRING,
				],
			);
			if ([] === $ids) {
				return [];
			}

			return $this->users->findBy(['id' => array_map(static fn (mixed $id): int => (int) $id, $ids)], null, null, null, ['filterBySite' => false]);
		}

		return $this->users->findAll(['filterBySite' => false]);
	}
}
