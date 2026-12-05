<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Resolves the safe internal login URL for unauthenticated intranet visitors
 * (either `/login` or `/api/auth/sso/{slug}/login` when auto-SSO redirect is enabled).
 */
final readonly class IntranetLoginRedirectResolver
{
	/**
	 * @param iterable<IntranetLoginRedirectProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.intranet_login_redirect_provider')]
		private iterable $providers = [],
	) {
	}

	public function resolveLoginUrl(?Site $site): string
	{
		if (null === $site) {
			return '/login';
		}

		$config = IntranetSiteConfig::fromSite($site);
		if (!$config->autoRedirectSso || null === $config->defaultSsoProviderSlug) {
			return '/login';
		}

		foreach ($this->providers as $provider) {
			$url = $provider->resolveSsoLoginUrl($site, $config->defaultSsoProviderSlug);
			if (null !== $url && $this->isSafeInternalLoginUrl($url)) {
				return $url;
			}
		}

		return '/login';
	}

	public function isSafeInternalLoginUrl(string $url): bool
	{
		return str_starts_with($url, '/') &&
			!str_starts_with($url, '//') &&
			!str_starts_with($url, '/\\') &&
			1 !== preg_match('/[\x00-\x1f\x7f]/', $url);
	}
}
