<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Controller;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Repository\SsoProviderRepository;
use iikiti\Extension\SsoOidc\Service\OidcClientService;
use iikiti\Extension\SsoOidc\Service\SamlClientService;
use iikiti\Extension\SsoOidc\SsoOidcBundle;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsController]
final readonly class SsoAuthController
{
	public function __construct(
		private SsoProviderRepository $providers,
		private OidcClientService $oidc,
		private SamlClientService $saml,
		private UrlGeneratorInterface $urlGenerator,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[Route('/api/auth/sso/{slug}/login', name: 'api_auth_sso_login', methods: ['GET'], requirements: ['slug' => '[a-z0-9_-]+'], firewall: 'main')]
	public function login(string $slug, Request $request): RedirectResponse
	{
		$this->assertPluginActive();
		$siteId = $this->resolveCurrentSiteId();
		$provider = $this->providers->findEnabledBySlugForSite($slug, $siteId);
		if (null === $provider) {
			throw new NotFoundHttpException('SSO provider not found.');
		}
		$reauth = '1' === $request->query->getString('reauth');

		if (SsoProvider::PROTOCOL_OIDC === $provider->getProtocol()) {
			$callbackUrl = $this->urlGenerator->generate('api_auth_sso_oidc_callback', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL);

			return new RedirectResponse($this->oidc->buildAuthorizationUrl($provider, $callbackUrl, $siteId, $reauth));
		}

		$acsUrl = $this->urlGenerator->generate('api_auth_sso_saml_acs', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL);
		$metadataUrl = $this->urlGenerator->generate('api_auth_sso_saml_metadata', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL);
		$nonce = bin2hex(random_bytes(32));

		$response = new RedirectResponse($this->saml->buildLoginRedirectUrl(
			$provider,
			$acsUrl,
			$metadataUrl,
			null,
			$reauth,
			$nonce,
		));

		$isSecure = $request->isSecure();
		$response->headers->setCookie(Cookie::create(
			name: $isSecure ? SamlClientService::COOKIE_HTTPS : SamlClientService::COOKIE_DEV,
			value: $nonce,
			expire: time() + 600,
			path: '/',
			secure: $isSecure,
			httpOnly: true,
			sameSite: $isSecure ? Cookie::SAMESITE_NONE : Cookie::SAMESITE_LAX,
		));

		return $response;
	}

	#[Route('/api/auth/sso/oidc/{slug}/callback', name: 'api_auth_sso_oidc_callback', methods: ['GET'], requirements: ['slug' => '[a-z0-9_-]+'], firewall: 'main')]
	public function oidcCallbackFallback(): Response
	{
		throw new UnauthorizedHttpException('SSO', 'The SSO authenticator did not run.');
	}

	#[Route('/api/auth/sso/saml/{slug}/acs', name: 'api_auth_sso_saml_acs', methods: ['POST'], requirements: ['slug' => '[a-z0-9_-]+'], firewall: 'main')]
	public function samlAcsFallback(): Response
	{
		throw new UnauthorizedHttpException('SSO', 'The SSO authenticator did not run.');
	}

	#[Route('/api/auth/sso/saml/{slug}/metadata', name: 'api_auth_sso_saml_metadata', methods: ['GET'], requirements: ['slug' => '[a-z0-9_-]+'], firewall: 'main')]
	public function samlMetadata(string $slug): Response
	{
		$this->assertPluginActive();
		$provider = $this->providers->findEnabledBySlugForSite($slug, $this->resolveCurrentSiteId());
		if (null === $provider || SsoProvider::PROTOCOL_SAML !== $provider->getProtocol()) {
			throw new NotFoundHttpException('SAML SSO provider not found.');
		}

		$acsUrl = $this->urlGenerator->generate('api_auth_sso_saml_acs', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL);
		$metadataUrl = $this->urlGenerator->generate('api_auth_sso_saml_metadata', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL);

		return new Response(
			$this->saml->buildSpMetadataXml($provider, $acsUrl, $metadataUrl),
			Response::HTTP_OK,
			['Content-Type' => 'application/samlmetadata+xml; charset=utf-8'],
		);
	}

	private function assertPluginActive(): void
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(SsoOidcBundle::PLUGIN_SLUG)) {
			throw new NotFoundHttpException('SSO plugin is not active.');
		}
	}

	private function resolveCurrentSiteId(): ?int
	{
		try {
			$id = SiteRegistry::getCurrent()->getId();

			return null !== $id ? (int) $id : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
