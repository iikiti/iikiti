<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Security;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;
use iikiti\Extension\EcommerceCore\EcommerceCoreBundle;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Enforces site-scoped authorization for B2B admin/finance endpoints via core
 * SiteAccessPolicy (global roles + site registration roles + RoleHierarchyInterface),
 * preventing cross-tenant role leakage.
 *
 * @extends Voter<string, mixed>
 */
final class B2bSiteVoter extends Voter
{
	public const string FINANCE = 'ECOMMERCE_B2B_FINANCE';
	public const string MANAGE = 'ECOMMERCE_B2B_MANAGE';

	public function __construct(
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[\Override]
	protected function supports(string $attribute, mixed $subject): bool
	{
		return in_array($attribute, [self::FINANCE, self::MANAGE], true);
	}

	#[\Override]
	protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
	{
		$user = $token->getUser();
		if (!$user instanceof User) {
			return false;
		}

		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}

		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return false;
		}
		$site = SiteRegistry::getCurrent();
		$rawSiteId = $site->getId();
		if (null === $rawSiteId || (int) $rawSiteId <= 0) {
			return false;
		}
		$siteId = (int) $rawSiteId;

		if (is_int($subject) && $subject !== $siteId) {
			return false;
		}
		if (is_object($subject) && method_exists($subject, 'getSiteId') && (int) $subject->getSiteId() !== $siteId) {
			return false;
		}

		$allowedRoles = match ($attribute) {
			self::MANAGE => ['ROLE_ADMIN', 'ROLE_SITE_MANAGER', EcommerceCoreBundle::ROLE_ECOMMERCE_MANAGER],
			self::FINANCE => ['ROLE_ADMIN', 'ROLE_SITE_MANAGER', EcommerceCoreBundle::ROLE_ECOMMERCE_MANAGER, EcommerceB2bBundle::ROLE_ECOMMERCE_FINANCE],
			default => [],
		};

		return $this->siteAccessPolicy->canManageSite($user, $site, $allowedRoles);
	}
}
