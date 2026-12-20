<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Notification;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Component\Mime\Address;

/**
 * Resolves multiple workflow alert recipient targets (users, roles, and UserGroups)
 * into a deduplicated, site-authorized list of active user email addresses.
 */
final readonly class WorkflowAlertRecipientResolver
{
	public const int DEFAULT_MAX_RECIPIENTS = 100;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private SiteAccessPolicy $siteAccessPolicy,
		private ?Connection $connection = null,
		private ?DatabaseTableNameResolver $tableNames = null,
	) {
	}

	/**
	 * @param list<WorkflowAlertRecipientTarget> $targets
	 */
	public function resolve(Site $site, array $targets, int $maxRecipients = self::DEFAULT_MAX_RECIPIENTS): ResolvedWorkflowRecipients
	{
		if ([] === $targets || $maxRecipients < 1) {
			return new ResolvedWorkflowRecipients([], false, 0);
		}

		$userIds = [];
		$roleKeys = [];
		$groupIds = [];

		foreach ($targets as $target) {
			match ($target->type) {
				WorkflowAlertRecipientTarget::TYPE_USER => $userIds[(int) $target->value] = (int) $target->value,
				WorkflowAlertRecipientTarget::TYPE_ROLE => $roleKeys[(string) $target->value] = (string) $target->value,
				WorkflowAlertRecipientTarget::TYPE_GROUP => $groupIds[(string) $target->value] = (string) $target->value,
				default => null,
			};
		}

		$candidates = [];
		$userRepo = $this->entityManager->getRepository(User::class);

		// Resolve group members via indexed SQL on user_group_memberships instead of findAll().
		$sqlResolvedGroups = false;
		if ([] !== $groupIds && null !== $this->connection && null !== $this->tableNames) {
			$intGroupIds = array_values(array_map('intval', $groupIds));
			$table = $this->tableNames->resolve('user_group_memberships');
			/** @var list<int|string> $memberIds */
			$memberIds = $this->connection->fetchFirstColumn(
				sprintf('SELECT DISTINCT user_id FROM %s WHERE group_id IN (:groupIds)', $table),
				['groupIds' => $intGroupIds],
				['groupIds' => ArrayParameterType::INTEGER],
			);
			foreach ($memberIds as $mid) {
				$uid = (int) $mid;
				if ($uid > 0) {
					$userIds[$uid] = $uid;
				}
			}
			$sqlResolvedGroups = true;
		}

		if ([] !== $userIds) {
			foreach ($userRepo->findBy(['id' => array_values($userIds)]) as $user) {
				if (null !== $user->getId()) {
					$candidates[(int) $user->getId()] = $user;
				}
			}
		}

		$needFallbackGroupScan = [] !== $groupIds && !$sqlResolvedGroups;
		if ([] !== $roleKeys || $needFallbackGroupScan) {
			foreach ($userRepo->findAll() as $user) {
				if (null === $user->getId()) {
					continue;
				}
				if (!$user->isActive()) {
					continue;
				}
				$uid = (int) $user->getId();
				if (isset($candidates[$uid])) {
					continue;
				}

				if (
					$this->matchesAnyRole($user, $site, array_values($roleKeys)) ||
					($needFallbackGroupScan && $this->matchesAnyGroup($user, $site, array_values($groupIds)))
				) {
					$candidates[$uid] = $user;
				}
			}
		}

		$siteId = $site->getId();
		$addresses = [];
		$userIds = [];
		$seenEmails = [];
		$totalMatched = 0;

		foreach ($candidates as $user) {
			if (!$user->isActive()) {
				continue;
			}
			if (null !== $siteId && !$this->siteAccessPolicy->isGlobalAdmin($user) && !$user->registeredToSite($siteId)) {
				continue;
			}

			$email = $this->extractPrimaryEmail($user);
			if (null === $email) {
				continue;
			}

			$normalized = mb_strtolower($email);
			if (isset($seenEmails[$normalized])) {
				continue;
			}
			$seenEmails[$normalized] = true;
			++$totalMatched;

			if (count($addresses) < $maxRecipients) {
				$name = $user->getUsername() ?? '';
				$addresses[] = '' !== $name ? new Address($email, $name) : new Address($email);
				$resolvedUserId = $user->getId();
				if (null !== $resolvedUserId) {
					$userIds[] = (int) $resolvedUserId;
				}
			}
		}

		return new ResolvedWorkflowRecipients(
			addresses: $addresses,
			truncated: $totalMatched > $maxRecipients,
			totalMatched: $totalMatched,
			userIds: $userIds,
		);
	}

	/**
	 * @param list<string> $roleKeys
	 */
	private function matchesAnyRole(User $user, Site $site, array $roleKeys): bool
	{
		foreach ($roleKeys as $roleKey) {
			if ($this->siteAccessPolicy->hasSiteRole($user, $site, $roleKey)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $groupIds
	 */
	private function matchesAnyGroup(User $user, Site $site, array $groupIds): bool
	{
		if ([] === $groupIds) {
			return false;
		}
		$raw = $user->getProperties()->get('groups')?->getValue();
		if (!is_array($raw) || [] === $raw) {
			return false;
		}
		$userGroupIds = array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $raw);
		foreach ($groupIds as $groupId) {
			if (in_array($groupId, $userGroupIds, true)) {
				$siteId = $site->getId();

				return null === $siteId || $this->siteAccessPolicy->isGlobalAdmin($user) || $user->registeredToSite($siteId);
			}
		}

		return false;
	}

	private function extractPrimaryEmail(User $user): ?string
	{
		$emails = $user->getEmails();
		if (is_array($emails)) {
			foreach ($emails as $candidate) {
				if ('' !== trim($candidate) && str_contains($candidate, '@')) {
					return trim($candidate);
				}
			}
		}

		$identifier = $user->getUserIdentifier();
		if ('' !== trim($identifier) && str_contains($identifier, '@')) {
			return trim($identifier);
		}

		return null;
	}
}
