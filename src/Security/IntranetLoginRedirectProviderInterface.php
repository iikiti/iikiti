<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by SSO plugins (e.g., `iikiti-sso-oidc`) to resolve an internal
 * SSO initiation URL for a site's default intranet SSO provider.
 */
#[AutoconfigureTag('iikiti.intranet_login_redirect_provider')]
interface IntranetLoginRedirectProviderInterface
{
	/**
	 * Returns a safe internal path (e.g. `/api/auth/sso/{slug}/login`) when the
	 * provider is active and enabled for the site, or null to fall back to `/login`.
	 */
	public function resolveSsoLoginUrl(Site $site, string $providerSlug): ?string;
}
