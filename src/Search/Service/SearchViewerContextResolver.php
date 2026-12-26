<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\IntranetPrincipalResolver;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Resolves the authenticated viewer, site-admin flag, effective group IDs, and
 * intranet default access configuration shared by SearchService and plugins.
 */
final readonly class SearchViewerContextResolver
{
	/** @var list<string> */
	private const SITE_ADMIN_ROLES = ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	public function __construct(
		private Security $security,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?IntranetPrincipalResolver $principalResolver = null,
		private ?UserGroupMembershipService $membershipService = null,
	) {
	}

	public function resolve(?Site $currentSite, bool $includePrivateAssets = false): SearchViewerContext
	{
		$intranetConfig = IntranetSiteConfig::fromSite($currentSite);
		$viewer = null !== $this->principalResolver ?
			$this->principalResolver->resolveAuthenticatedUser() :
			(($user = $this->security->getUser()) instanceof User ? $user : null);
		$authenticated = $viewer instanceof User;
		$isSiteAdmin = $includePrivateAssets || ($viewer instanceof User && (
			true === $this->siteAccessPolicy?->isGlobalAdmin($viewer) ||
			(null !== $currentSite && true === $this->siteAccessPolicy?->canManageSite($viewer, $currentSite, self::SITE_ADMIN_ROLES))
		));
		$groupIds = $viewer instanceof User && null !== $viewer->getId() && null !== $this->membershipService ?
			$this->membershipService->getEffectiveGroupIdsForUser((int) $viewer->getId()) :
			[];

		return new SearchViewerContext(
			viewer: $viewer,
			authenticated: $authenticated,
			isSiteAdmin: $isSiteAdmin,
			groupIds: $groupIds,
			siteDefaultAccessMode: $intranetConfig->defaultAccessMode,
			siteDefaultGroupIds: $intranetConfig->defaultAllowedGroupIds,
		);
	}
}
