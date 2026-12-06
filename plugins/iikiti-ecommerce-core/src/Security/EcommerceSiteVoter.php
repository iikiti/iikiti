<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Security;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\EcommerceCore\EcommerceCoreBundle;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Enforces site-scoped authorization for all /api/admin/ecommerce/* endpoints via
 * core SiteAccessPolicy (global roles + site registration roles + RoleHierarchyInterface),
 * preventing cross-tenant role leakage.
 *
 * @extends Voter<string, mixed>
 */
final class EcommerceSiteVoter extends Voter
{
	public const MANAGE = 'ECOMMERCE_MANAGE';
	public const FULFILL = 'ECOMMERCE_FULFILL';
	public const SUPPORT = 'ECOMMERCE_SUPPORT';

	public function __construct(
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[\Override]
	protected function supports(string $attribute, mixed $subject): bool
	{
		return in_array($attribute, [self::MANAGE, self::FULFILL, self::SUPPORT], true);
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

		// If a site-owned entity or integer siteId is passed as subject, verify strict tenant match.
		if (is_int($subject) && $subject !== $siteId) {
			return false;
		}
		if (is_object($subject) && method_exists($subject, 'getSiteId') && (int) $subject->getSiteId() !== $siteId) {
			return false;
		}

		$allowedRoles = match ($attribute) {
			self::MANAGE => ['ROLE_ADMIN', 'ROLE_SITE_MANAGER', EcommerceCoreBundle::ROLE_ECOMMERCE_MANAGER],
			self::FULFILL => ['ROLE_ADMIN', 'ROLE_SITE_MANAGER', EcommerceCoreBundle::ROLE_ECOMMERCE_MANAGER, EcommerceCoreBundle::ROLE_ECOMMERCE_FULFILLMENT],
			self::SUPPORT => ['ROLE_ADMIN', 'ROLE_SITE_MANAGER', EcommerceCoreBundle::ROLE_ECOMMERCE_MANAGER, EcommerceCoreBundle::ROLE_ECOMMERCE_SUPPORT],
			default => [],
		};

		return $this->siteAccessPolicy->canManageSite($user, $site, $allowedRoles);
	}
}
