<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewPolicy;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;

/**
 * Resolves effective review cadence (days) and assignee for a content object:
 * 1. Per-object override (`0` = exempt, `>0` = custom cadence)
 * 2. Most specific matching enabled policy (exact content_type before `*`, longest path_prefix, priority, id)
 * 3. Site default cadence (`0` = disabled)
 */
final readonly class ContentStalenessPolicyResolver
{
	/**
	 * @param list<ContentHealthReviewPolicy> $sitePolicies
	 *
	 * @return array{
	 *     cadenceDays: int,
	 *     policy: ?ContentHealthReviewPolicy,
	 *     assigneeType: string,
	 *     assigneeRoleKey: ?string,
	 *     assigneeUserId: ?int,
	 * }
	 */
	public function resolve(
		string $objectType,
		?string $path,
		?ContentHealthReviewState $state,
		array $sitePolicies,
		int $siteDefaultCadenceDays,
		string $siteDefaultRoleKey = 'ROLE_EDITOR',
	): array {
		$matched = $this->matchBestPolicy($objectType, $path, $sitePolicies);

		$assigneeType = ContentHealthReviewPolicy::ASSIGNEE_ROLE;
		$assigneeRoleKey = $siteDefaultRoleKey;
		$assigneeUserId = null;

		if (null !== $matched) {
			$assigneeType = $matched->getAssigneeType();
			$assigneeRoleKey = $matched->getAssigneeRoleKey() ?? $siteDefaultRoleKey;
			$assigneeUserId = $matched->getAssigneeUserId();
		}

		if (null !== $state && null !== $state->getAssigneeOverrideUserId()) {
			$assigneeType = ContentHealthReviewPolicy::ASSIGNEE_USER;
			$assigneeUserId = $state->getAssigneeOverrideUserId();
		}

		// 1. Per-object override
		if (null !== $state && null !== $state->getCadenceOverrideDays()) {
			return [
				'cadenceDays' => $state->getCadenceOverrideDays(),
				'policy' => $matched,
				'assigneeType' => $assigneeType,
				'assigneeRoleKey' => $assigneeRoleKey,
				'assigneeUserId' => $assigneeUserId,
			];
		}

		// 2. Matched policy
		if (null !== $matched) {
			return [
				'cadenceDays' => $matched->getCadenceDays(),
				'policy' => $matched,
				'assigneeType' => $assigneeType,
				'assigneeRoleKey' => $assigneeRoleKey,
				'assigneeUserId' => $assigneeUserId,
			];
		}

		// 3. Site default
		return [
			'cadenceDays' => max(0, $siteDefaultCadenceDays),
			'policy' => null,
			'assigneeType' => $assigneeType,
			'assigneeRoleKey' => $assigneeRoleKey,
			'assigneeUserId' => $assigneeUserId,
		];
	}

	/**
	 * @param list<ContentHealthReviewPolicy> $policies
	 */
	private function matchBestPolicy(string $objectType, ?string $path, array $policies): ?ContentHealthReviewPolicy
	{
		$normalizedType = strtolower(trim($objectType));
		$normalizedPath = null !== $path && '' !== trim($path) ? '/'.ltrim(trim($path), '/') : null;

		$candidates = [];
		foreach ($policies as $policy) {
			if (!$policy->isEnabled()) {
				continue;
			}
			$pType = strtolower($policy->getContentType());
			if ('*' !== $pType && $pType !== $normalizedType) {
				continue;
			}
			$prefix = $policy->getPathPrefix();
			if (null !== $prefix && '' !== $prefix) {
				if (null === $normalizedPath) {
					continue;
				}
				$normPrefix = rtrim(strtolower($prefix), '/');
				$normPath = strtolower($normalizedPath);
				if ('' !== $normPrefix && $normPath !== $normPrefix && !str_starts_with($normPath, $normPrefix.'/')) {
					continue;
				}
			}
			$candidates[] = $policy;
		}

		if ([] === $candidates) {
			return null;
		}

		usort($candidates, static function (ContentHealthReviewPolicy $a, ContentHealthReviewPolicy $b): int {
			// Exact content_type before wildcard '*'
			$aExact = '*' !== $a->getContentType() ? 0 : 1;
			$bExact = '*' !== $b->getContentType() ? 0 : 1;
			if ($aExact !== $bExact) {
				return $aExact <=> $bExact;
			}
			// Longest path_prefix first
			$aLen = strlen($a->getPathPrefix() ?? '');
			$bLen = strlen($b->getPathPrefix() ?? '');
			if ($aLen !== $bLen) {
				return $bLen <=> $aLen;
			}
			// Ascending priority, then id
			if ($a->getPriority() !== $b->getPriority()) {
				return $a->getPriority() <=> $b->getPriority();
			}

			return ($a->getId() ?? 0) <=> ($b->getId() ?? 0);
		});

		return $candidates[0];
	}
}
