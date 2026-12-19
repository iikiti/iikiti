<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceSubscriptions\Contract\SubscriptionEntitlementCheckerInterface;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;

/**
 * Evaluates active subscription entitlements and reconciles plan-granted
 * UserGroup memberships via UserGroupMembershipService with subscription provenance.
 */
final readonly class SubscriptionEntitlementService implements SubscriptionEntitlementCheckerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ?UserGroupMembershipService $groupMembershipService = null,
	) {
	}

	#[\Override]
	public function hasActiveSubscription(int $siteId, int $userId, array $requiredPlanIds = []): bool
	{
		if ($siteId <= 0 || $userId <= 0) {
			return false;
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$now = new \DateTimeImmutable()->format('Y-m-d H:i:s');

		if ([] === $requiredPlanIds) {
			$count = (int) $conn->fetchOne(
				sprintf(
					"SELECT COUNT(*) FROM %s.ecommerce_subscriptions WHERE site_id = :siteId AND user_id = :userId AND ((state IN ('active', 'trialing') AND current_period_end >= :now) OR (state = 'past_due' AND grace_period_ends_at IS NOT NULL AND grace_period_ends_at >= :now))",
					$qSchema,
				),
				['siteId' => $siteId, 'userId' => $userId, 'now' => $now],
			);

			return $count > 0;
		}

		$count = (int) $conn->fetchOne(
			sprintf(
				"SELECT COUNT(*) FROM %s.ecommerce_subscriptions WHERE site_id = :siteId AND user_id = :userId AND ((state IN ('active', 'trialing') AND current_period_end >= :now) OR (state = 'past_due' AND grace_period_ends_at IS NOT NULL AND grace_period_ends_at >= :now)) AND plan_id IN (:planIds)",
				$qSchema,
			),
			['siteId' => $siteId, 'userId' => $userId, 'now' => $now, 'planIds' => $requiredPlanIds],
			['planIds' => ArrayParameterType::INTEGER],
		);

		return $count > 0;
	}

	/**
	 * Reconciles UserGroup memberships granted by active/trialing subscription plans on the site.
	 */
	public function syncUserGroupMemberships(int $siteId, int $userId): void
	{
		if (null === $this->groupMembershipService || $siteId <= 0 || $userId <= 0) {
			return;
		}

		$now = new \DateTimeImmutable();
		$subs = $this->entityManager->getRepository(Subscription::class)->findBy([
			'siteId' => $siteId,
			'userId' => $userId,
		]);
		$planIds = array_values(array_unique(array_map(static fn (Subscription $s): int => $s->getPlanId(), $subs)));
		$planGroupMap = [];
		if ([] !== $planIds) {
			$plans = $this->entityManager->getRepository(SubscriptionPlan::class)->findBy([
				'siteId' => $siteId,
				'id' => $planIds,
			]);
			foreach ($plans as $plan) {
				$gid = $plan->getGrantUserGroupId();
				if (null !== $gid && $gid > 0 && null !== $plan->getId()) {
					$planGroupMap[$plan->getId()] = $gid;
				}
			}
		}

		$candidateGroupIds = [];
		foreach ($subs as $sub) {
			if (
				$sub->isEntitled($now) &&
				isset($planGroupMap[$sub->getPlanId()])
			) {
				$candidateGroupIds[$planGroupMap[$sub->getPlanId()]] = true;
			}
		}

		$grantedGroupIds = [];
		if ([] !== $candidateGroupIds) {
			$groups = $this->entityManager->getRepository(UserGroup::class)->findBy(['id' => array_keys($candidateGroupIds)]);
			foreach ($groups as $group) {
				$groupId = $group->getId();
				if (null !== $groupId && !$group->isSystem() && !$group->isHidden()) {
					$grantedGroupIds[] = (int) $groupId;
				}
			}
		}

		$this->groupMembershipService->reconcileSourceMemberships(
			UserGroupMembershipService::subscriptionSourceKey($siteId),
			$userId,
			$grantedGroupIds,
		);
	}
}
