<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Security;

use iikiti\CMS\Authentication\Login\LoginOption;
use iikiti\CMS\Authentication\Login\LoginOptionProviderInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\MfaWebauthn\MfaWebauthnBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final readonly class WebauthnLoginOptionProvider implements LoginOptionProviderInterface
{
	public function __construct(
		private UrlGeneratorInterface $urlGenerator,
		private CsrfTokenManagerInterface $csrfTokens,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function getLoginOptions(Request $request, ?Site $site): array
	{
		if (null !== $this->activationChecker) {
			$active = null !== $site
				? $this->activationChecker->isActiveForSite(MfaWebauthnBundle::PLUGIN_SLUG, $site)
				: $this->activationChecker->isActive(MfaWebauthnBundle::PLUGIN_SLUG);
			if (!$active) {
				return [];
			}
		}

		return [
			new LoginOption(
				id: 'webauthn-passkey',
				label: 'Sign in with Passkey',
				kind: 'webauthn',
				actionUrl: $this->urlGenerator->generate('api_auth_webauthn_login_verify'),
				icon: 'key-round',
				scriptUrl: '/plugin-assets/iikiti-mfa-webauthn/dist/webauthn-client.js',
				dataAttributes: [
					'webauthn-options-url' => $this->urlGenerator->generate('api_auth_webauthn_login_options'),
					'webauthn-verify-url' => $this->urlGenerator->generate('api_auth_webauthn_login_verify'),
					'webauthn-csrf-token' => $this->csrfTokens->getToken('webauthn_login')->getValue(),
				],
				priority: 10,
			),
		];
	}
}
