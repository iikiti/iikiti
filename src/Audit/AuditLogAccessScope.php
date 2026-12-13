<?php

declare(strict_types=1);

namespace iikiti\CMS\Audit;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Resolves the tenant site scope enforced for audit log reads.
 *
 * Returns null for global administrators (unrestricted), or the current
 * manageable site ID for site-scoped administrators.
 */
final readonly class AuditLogAccessScope
{
	public function __construct(
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?Security $security = null,
	) {
	}

	public function resolveEnforcedSiteId(): ?int
	{
		$user = $this->security?->getUser();
		if ($user instanceof User && true === $this->siteAccessPolicy?->isGlobalAdmin($user)) {
			return null;
		}
		if (!$user instanceof User || !SiteRegistry::hasCurrent()) {
			throw new AccessDeniedHttpException('Site context is required to view audit logs.');
		}
		$site = SiteRegistry::getCurrent();
		$siteId = $site->getId();
		if (null === $siteId || (int) $siteId <= 0 || true !== $this->siteAccessPolicy?->canManageSite($user, $site, ['ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			throw new AccessDeniedHttpException('You do not have permission to view audit logs for this site.');
		}

		return (int) $siteId;
	}
}
