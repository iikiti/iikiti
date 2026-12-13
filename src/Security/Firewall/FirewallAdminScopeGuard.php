<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\Firewall\Admin\FirewallSiteScope;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Enforces global-admin vs. site-admin authorization across firewall admin
 * API providers and processors. Always fails closed when security context
 * or SiteAccessPolicy is unavailable.
 */
final readonly class FirewallAdminScopeGuard
{
	public function __construct(
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	public function assertGlobalAccess(): void
	{
		$user = $this->security?->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException('Only global administrators can access global firewall settings.');
		}
	}

	/**
	 * Enforces site-admin access when `siteId` is present in URI variables,
	 * or global-admin access for global (`siteId = 0`) firewall resources.
	 *
	 * @param array<string, mixed> $uriVariables
	 */
	public function assertScopeAccess(array $uriVariables): void
	{
		if (!array_key_exists('siteId', $uriVariables)) {
			$this->assertGlobalAccess();

			return;
		}

		$user = $this->security?->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy) {
			throw new AccessDeniedHttpException('Authentication and site access policy are required.');
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return;
		}
		if (!SiteRegistry::hasCurrent()) {
			throw new AccessDeniedHttpException('Site context is required to manage site firewall rules.');
		}

		$site = FirewallSiteScope::assertCurrent($uriVariables);
		if (!$this->siteAccessPolicy->canManageSite($user, $site)) {
			throw new AccessDeniedHttpException('You do not have permission to manage firewall rules for this site.');
		}
	}
}
