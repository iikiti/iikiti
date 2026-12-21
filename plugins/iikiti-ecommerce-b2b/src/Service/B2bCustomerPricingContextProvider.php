<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommerceCore\Contract\CustomerPricingContext;
use iikiti\Extension\EcommerceCore\Contract\CustomerPricingContextProviderInterface;
use iikiti\Extension\EcommercePromotions\Entity\AccountType;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Resolves B2B company-inherited AccountType pricing context for active company members.
 * Priority 200 runs BEFORE AccountTypePricingContextProvider (priority 100) so company
 * pricing always overrides individual assignments for active B2B buyers.
 */
final class B2bCustomerPricingContextProvider implements CustomerPricingContextProviderInterface, ResetInterface
{
	/** @var array<string, CustomerPricingContext|false> */
	private array $memo = [];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 200;
	}

	#[\Override]
	public function resolveContext(int $siteId, int $userId, array $baseUserGroupIds): ?CustomerPricingContext
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(EcommerceB2bBundle::PLUGIN_SLUG)) {
			return null;
		}

		$key = $siteId.':'.$userId;
		if (array_key_exists($key, $this->memo)) {
			return false === $this->memo[$key] ? null : $this->memo[$key];
		}

		$result = ProfilerTimer::measure('iikiti.ecommerce.b2b.pricing_context', function () use ($siteId, $userId, $baseUserGroupIds): ?CustomerPricingContext {
			/** @var B2bCompanyMember|null $member */
			$member = $this->entityManager->getRepository(B2bCompanyMember::class)->findOneBy([
				'siteId' => $siteId,
				'userId' => $userId,
				'status' => B2bCompanyMember::STATUS_ACTIVE,
			]);
			if (!$member instanceof B2bCompanyMember) {
				return null;
			}

			/** @var B2bCompany|null $company */
			$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy([
				'id' => $member->getCompanyId(),
				'siteId' => $siteId,
				'status' => B2bCompany::STATUS_ACTIVE,
			]);
			if (!$company instanceof B2bCompany) {
				return null;
			}

			$accountTypeId = $company->getAccountTypeId();
			$accountType = null;
			if (null !== $accountTypeId) {
				/** @var AccountType|null $candidate */
				$candidate = $this->entityManager->getRepository(AccountType::class)->findOneBy([
					'id' => $accountTypeId,
					'siteId' => $siteId,
					'enabled' => true,
				]);
				if ($candidate instanceof AccountType && $candidate->isB2bEligible()) {
					$accountType = $candidate;
				}
			}

			$groups = $baseUserGroupIds;
			if (null !== $accountType && null !== $accountType->getUserGroupId()) {
				$groups[] = $accountType->getUserGroupId();
			}
			$groups = array_values(array_unique(array_map('intval', $groups)));
			sort($groups);

			return new CustomerPricingContext(
				siteId: $siteId,
				userId: $userId,
				isAuthenticated: true,
				userGroupIds: $groups,
				accountTypeId: $accountType?->getId(),
				accountTypeCode: $accountType?->getCode(),
				accountSegment: $accountType?->getSegment(),
				accountBadgeLabel: $accountType?->getBadgeLabel(),
				companyId: $company->getId(),
				defaultDiscountBps: $accountType?->getDefaultDiscountBps() ?? 0,
				discountStackingMode: $accountType?->getDiscountStackingMode() ?? AccountType::STACK_FALLBACK_ONLY,
				allowCoupons: $accountType?->isAllowCoupons() ?? true,
			);
		}, 'ecommerce');

		$this->memo[$key] = $result ?? false;

		return $result;
	}

	#[\Override]
	public function reset(): void
	{
		$this->memo = [];
	}
}
