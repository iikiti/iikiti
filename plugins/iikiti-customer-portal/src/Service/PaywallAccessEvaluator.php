<?php

declare(strict_types=1);

namespace iikiti\Extension\CustomerPortal\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceSubscriptions\Contract\SubscriptionEntitlementCheckerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Fail-closed server-side evaluator for `portal_paywall` gated content blocks.
 */
final readonly class PaywallAccessEvaluator
{
	public function __construct(
		private PortalCapabilityResolver $capabilities,
		private ?SubscriptionEntitlementCheckerInterface $subscriptionChecker = null,
		private ?UserGroupMembershipService $groupMembershipService = null,
		private ?Security $security = null,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @param array<string,mixed> $config
	 */
	public function isAllowed(?Site $site, ?User $user, array $config): bool
	{
		$eval = function () use ($site, $user, $config): bool {
			if (null === $user || null === $user->getId()) {
				return false;
			}

			$mode = is_string($config['gateMode'] ?? null) ? $config['gateMode'] : 'subscription';

			return match ($mode) {
				'authenticated' => true,
				'role' => $this->hasAnyRole($user, $this->parseCsvStrings($config['requiredRoles'] ?? '')),
				'user_group' => $this->hasAnyGroup($user, $this->parseStrictCsvInts($config['requiredGroupIds'] ?? '')),
				'subscription' => $this->hasSubscription($site, $user, $config['requiredPlanIds'] ?? ''),
				default => false,
			};
		};

		if (null !== $this->profilerTimer) {
			return (bool) $this->profilerTimer->measure('iikiti.portal.paywall_eval', $eval, 'portal');
		}

		return $eval();
	}

	private function hasSubscription(?Site $site, User $user, mixed $rawPlanIds): bool
	{
		if (null === $site || null === $site->getId() || $site->getId() <= 0) {
			return false;
		}
		$caps = $this->capabilities->resolve($site);
		if (!$caps['ecommerceSubscriptions'] || null === $this->subscriptionChecker) {
			return false;
		}

		$requiredPlanIds = $this->parseStrictCsvInts($rawPlanIds);
		if (null === $requiredPlanIds) {
			// Fail closed when editor configured a non-empty malformed plan ID list.
			return false;
		}

		return $this->subscriptionChecker->hasActiveSubscription(
			$site->getId(),
			(int) $user->getId(),
			$requiredPlanIds,
		);
	}

	/**
	 * @param list<string> $requiredRoles
	 */
	private function hasAnyRole(User $user, array $requiredRoles): bool
	{
		if ([] === $requiredRoles) {
			return false;
		}
		if (null !== $this->security) {
			foreach ($requiredRoles as $role) {
				if ($this->security->isGranted($role)) {
					return true;
				}
			}

			return false;
		}

		$userRoles = $user->getRoles();
		foreach ($requiredRoles as $role) {
			if (in_array($role, $userRoles, true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<int>|null $requiredGroupIds
	 */
	private function hasAnyGroup(User $user, ?array $requiredGroupIds): bool
	{
		if (null === $requiredGroupIds || [] === $requiredGroupIds || null === $user->getId()) {
			return false;
		}
		if (null === $this->groupMembershipService) {
			return false;
		}

		$userGroups = $this->groupMembershipService->getEffectiveGroupIdsForUser($user->getId());
		foreach ($requiredGroupIds as $gid) {
			if (in_array($gid, $userGroups, true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Parses a comma-separated list of positive integers.
	 * Returns `[]` for empty input, or `null` if any non-empty token is malformed.
	 *
	 * @return list<int>|null
	 */
	private function parseStrictCsvInts(mixed $value): ?array
	{
		if (null === $value || '' === $value) {
			return [];
		}
		if (!is_string($value)) {
			return null;
		}
		$trimmed = trim($value);
		if ('' === $trimmed) {
			return [];
		}

		$out = [];
		foreach (explode(',', $trimmed) as $part) {
			$token = trim($part);
			if ('' === $token || 1 !== preg_match('/^[1-9]\d*$/', $token)) {
				return null;
			}
			$out[] = (int) $token;
		}

		return array_values(array_unique($out));
	}

	/**
	 * @return list<string>
	 */
	private function parseCsvStrings(mixed $value): array
	{
		if (!is_string($value) || '' === trim($value)) {
			return [];
		}
		$out = [];
		foreach (explode(',', $value) as $part) {
			$trimmed = trim($part);
			if ('' !== $trimmed) {
				$out[] = $trimmed;
			}
		}

		return array_values(array_unique($out));
	}
}
