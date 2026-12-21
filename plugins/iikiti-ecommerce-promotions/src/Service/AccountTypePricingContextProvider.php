<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCore\Contract\CustomerPricingContext;
use iikiti\Extension\EcommerceCore\Contract\CustomerPricingContextProviderInterface;
use iikiti\Extension\EcommercePromotions\Entity\AccountType;
use iikiti\Extension\EcommercePromotions\Entity\AccountTypeAssignment;

/**
 * Resolves individual (B2C or wholesale) AccountType pricing context.
 * Priority 100 runs AFTER B2bCustomerPricingContextProvider (priority 200) so
 * B2B company inheritance always takes precedence for company members.
 *
 * Precedence:
 *   1. Active direct AccountTypeAssignment (expires_at IS NULL OR expires_at > now)
 *      with AccountType.enabled = true. Linked user_group_id is merged in-memory
 *      ONLY while active so expired assignments can never resurrect via fallback.
 *   2. Highest-priority enabled AccountType whose user_group_id is in baseUserGroupIds
 *      (excluding `account_type:%` provenance rows; deterministic tie-break by lowest id).
 */
final readonly class AccountTypePricingContextProvider implements CustomerPricingContextProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 100;
	}

	#[\Override]
	public function resolveContext(int $siteId, int $userId, array $baseUserGroupIds): ?CustomerPricingContext
	{
		$now = new \DateTimeImmutable();

		/** @var AccountTypeAssignment|null $assignment */
		$assignment = $this->entityManager->getRepository(AccountTypeAssignment::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
		]);
		if ($assignment instanceof AccountTypeAssignment && $assignment->isActiveAt($now)) {
			/** @var AccountType|null $type */
			$type = $this->entityManager->getRepository(AccountType::class)->findOneBy([
				'id' => $assignment->getAccountTypeId(),
				'siteId' => $siteId,
				'enabled' => true,
			]);
			if ($type instanceof AccountType) {
				$extraGroups = null !== $type->getUserGroupId() ? [$type->getUserGroupId()] : [];

				return $this->buildContext($siteId, $userId, $type, array_merge($baseUserGroupIds, $extraGroups));
			}
		}

		if ([] === $baseUserGroupIds) {
			return null;
		}

		/** @var list<AccountType> $candidates */
		$candidates = $this->entityManager->getRepository(AccountType::class)->findBy([
			'siteId' => $siteId,
			'enabled' => true,
		]);
		$best = null;
		foreach ($candidates as $candidate) {
			$gid = $candidate->getUserGroupId();
			if (null === $gid || !in_array($gid, $baseUserGroupIds, true)) {
				continue;
			}
			if (
				null === $best ||
				$candidate->getPriority() > $best->getPriority() ||
				($candidate->getPriority() === $best->getPriority() && ($candidate->getId() ?? PHP_INT_MAX) < ($best->getId() ?? PHP_INT_MAX))
			) {
				$best = $candidate;
			}
		}

		return $best instanceof AccountType ? $this->buildContext($siteId, $userId, $best, $baseUserGroupIds) : null;
	}

	/**
	 * @param list<int> $groupIds
	 */
	private function buildContext(int $siteId, int $userId, AccountType $type, array $groupIds): CustomerPricingContext
	{
		$merged = array_values(array_unique(array_map('intval', $groupIds)));
		sort($merged);

		return new CustomerPricingContext(
			siteId: $siteId,
			userId: $userId,
			isAuthenticated: true,
			userGroupIds: $merged,
			accountTypeId: $type->getId(),
			accountTypeCode: $type->getCode(),
			accountSegment: $type->getSegment(),
			accountBadgeLabel: $type->getBadgeLabel(),
			companyId: null,
			defaultDiscountBps: $type->getDefaultDiscountBps(),
			discountStackingMode: $type->getDiscountStackingMode(),
			allowCoupons: $type->isAllowCoupons(),
		);
	}
}
