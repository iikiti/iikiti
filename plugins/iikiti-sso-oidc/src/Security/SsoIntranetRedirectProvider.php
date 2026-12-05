<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Security;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Security\IntranetLoginRedirectProviderInterface;
use iikiti\Extension\SsoOidc\Repository\SsoProviderRepository;
use iikiti\Extension\SsoOidc\SsoOidcBundle;

/**
 * Resolves the safe internal SSO login initiation URL for intranet sites
 * configured with `autoRedirectSso = true` and a `defaultSsoProviderSlug`.
 */
final readonly class SsoIntranetRedirectProvider implements IntranetLoginRedirectProviderInterface
{
	public function __construct(
		private SsoProviderRepository $providers,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function resolveSsoLoginUrl(Site $site, string $providerSlug): ?string
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(SsoOidcBundle::PLUGIN_SLUG)) {
			return null;
		}

		$siteId = null !== $site->getId() ? (int) $site->getId() : null;
		$provider = $this->providers->findEnabledBySlugForSite($providerSlug, $siteId);
		if (null === $provider) {
			return null;
		}

		return '/api/auth/sso/'.rawurlencode($provider->getSlug()).'/login';
	}
}
