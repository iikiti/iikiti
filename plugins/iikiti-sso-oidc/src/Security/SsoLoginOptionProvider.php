<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Security;

use iikiti\CMS\Authentication\Login\LoginOption;
use iikiti\CMS\Authentication\Login\LoginOptionProviderInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\SsoOidc\Repository\SsoProviderRepository;
use iikiti\Extension\SsoOidc\SsoOidcBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class SsoLoginOptionProvider implements LoginOptionProviderInterface
{
	public function __construct(
		private SsoProviderRepository $providers,
		private UrlGeneratorInterface $urlGenerator,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function getLoginOptions(Request $request, ?Site $site): array
	{
		if (null !== $this->activationChecker) {
			$active = null !== $site ?
				$this->activationChecker->isActiveForSite(SsoOidcBundle::PLUGIN_SLUG, $site) :
				$this->activationChecker->isActive(SsoOidcBundle::PLUGIN_SLUG);
			if (!$active) {
				return [];
			}
		}

		$options = [];
		$siteId = null !== $site?->getId() ? (int) $site->getId() : null;
		foreach ($this->providers->findEnabledForSite($siteId) as $provider) {
			$options[] = new LoginOption(
				id: 'sso-'.$provider->getSlug(),
				label: $provider->getButtonLabel() ?? sprintf('Sign in with %s', $provider->getName()),
				kind: 'sso',
				actionUrl: $this->urlGenerator->generate('api_auth_sso_login', ['slug' => $provider->getSlug()]),
				icon: 'shield-check',
				priority: 20 + $provider->getPriority(),
			);
		}

		return $options;
	}
}
