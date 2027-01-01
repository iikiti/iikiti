<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Security;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Authentication\AuthPassportAttributes;
use iikiti\CMS\Authentication\Token\AuthenticationToken;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\TargetPathStorage;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Repository\SsoProviderRepository;
use iikiti\Extension\SsoOidc\Service\OidcClientService;
use iikiti\Extension\SsoOidc\Service\SamlClientService;
use iikiti\Extension\SsoOidc\Service\SsoGroupSynchronizer;
use iikiti\Extension\SsoOidc\Service\SsoRoleSynchronizer;
use iikiti\Extension\SsoOidc\Service\SsoUserProvisioner;
use iikiti\Extension\SsoOidc\SsoOidcBundle;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Symfony Security authenticator handling OIDC callback and SAML 2.0 ACS requests.
 */
#[AutoconfigureTag('iikiti.main_firewall_authenticator')]
final class SsoAuthenticator extends AbstractAuthenticator
{
	/**
	 * @param SsoProviderRepository|\Closure():SsoProviderRepository     $providers
	 * @param OidcClientService|\Closure():OidcClientService             $oidc
	 * @param SamlClientService|\Closure():SamlClientService             $saml
	 * @param SsoUserProvisioner|\Closure():SsoUserProvisioner           $provisioner
	 * @param SsoRoleSynchronizer|\Closure():SsoRoleSynchronizer         $roleSync
	 * @param AuditRecorder|\Closure():?AuditRecorder|null               $auditRecorder
	 * @param SsoGroupSynchronizer|\Closure():?SsoGroupSynchronizer|null $groupSync
	 */
	public function __construct(
		#[AutowireServiceClosure(SsoProviderRepository::class)]
		private readonly SsoProviderRepository|\Closure $providers,
		#[AutowireServiceClosure(OidcClientService::class)]
		private readonly OidcClientService|\Closure $oidc,
		#[AutowireServiceClosure(SamlClientService::class)]
		private readonly SamlClientService|\Closure $saml,
		#[AutowireServiceClosure(SsoUserProvisioner::class)]
		private readonly SsoUserProvisioner|\Closure $provisioner,
		#[AutowireServiceClosure(SsoRoleSynchronizer::class)]
		private readonly SsoRoleSynchronizer|\Closure $roleSync,
		private readonly UrlGeneratorInterface $urlGenerator,
		private readonly TargetPathStorage $targetPathStorage,
		private readonly ?PluginActivationChecker $activationChecker = null,
		#[AutowireServiceClosure(AuditRecorder::class)]
		private readonly AuditRecorder|\Closure|null $auditRecorder = null,
		#[AutowireServiceClosure(SsoGroupSynchronizer::class)]
		private readonly SsoGroupSynchronizer|\Closure|null $groupSync = null,
	) {
	}

	public function supports(Request $request): bool
	{
		$path = $request->getPathInfo();
		$matches = ($request->isMethod(Request::METHOD_GET) && 1 === preg_match('#^/api/auth/sso/oidc/([a-z0-9_-]+)/callback$#', $path)) ||
			($request->isMethod(Request::METHOD_POST) && 1 === preg_match('#^/api/auth/sso/saml/([a-z0-9_-]+)/acs$#', $path));
		if (!$matches) {
			return false;
		}

		return null === $this->activationChecker || $this->activationChecker->isActive(SsoOidcBundle::PLUGIN_SLUG);
	}

	public function authenticate(Request $request): Passport
	{
		$path = $request->getPathInfo();
		$isOidc = 1 === preg_match('#^/api/auth/sso/oidc/([a-z0-9_-]+)/callback$#', $path, $oidcMatch);
		$isSaml = !$isOidc && 1 === preg_match('#^/api/auth/sso/saml/([a-z0-9_-]+)/acs$#', $path, $samlMatch);
		$slug = $isOidc ? $oidcMatch[1] : ($samlMatch[1] ?? '');

		$siteId = $this->resolveCurrentSiteId();
		$providers = $this->providers instanceof \Closure ? ($this->providers)() : $this->providers;
		$provider = $providers->findEnabledBySlugForSite($slug, $siteId);
		if (null === $provider) {
			throw new CustomUserMessageAuthenticationException('SSO provider is not available.');
		}

		try {
			if ($isOidc && SsoProvider::PROTOCOL_OIDC === $provider->getProtocol()) {
				$callbackUrl = $this->urlGenerator->generate('api_auth_sso_oidc_callback', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL);
				$oidc = $this->oidc instanceof \Closure ? ($this->oidc)() : $this->oidc;
				$assertion = $oidc->handleCallback($provider, $request, $callbackUrl);
			} elseif ($isSaml && SsoProvider::PROTOCOL_SAML === $provider->getProtocol()) {
				$acsUrl = $this->urlGenerator->generate('api_auth_sso_saml_acs', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL);
				$metadataUrl = $this->urlGenerator->generate('api_auth_sso_saml_metadata', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL);
				$saml = $this->saml instanceof \Closure ? ($this->saml)() : $this->saml;
				$assertion = $saml->handleAcs($provider, $request, $acsUrl, $metadataUrl);
			} else {
				throw new \InvalidArgumentException('SSO protocol mismatch for provider.');
			}

			$provisioner = $this->provisioner instanceof \Closure ? ($this->provisioner)() : $this->provisioner;
			['user' => $user, 'identity' => $identity] = $provisioner->resolveOrProvision($provider, $assertion);
			if (!$user->isActive()) {
				throw new CustomUserMessageAccountStatusException('Account is deactivated.');
			}
			$roleSync = $this->roleSync instanceof \Closure ? ($this->roleSync)() : $this->roleSync;
			$roleSync->synchronize($provider, $identity, $user, $assertion, $siteId ?? 0);
			$groupSync = $this->groupSync instanceof \Closure ? ($this->groupSync)() : $this->groupSync;
			$groupSync?->synchronize($provider, $user, $assertion);
		} catch (\Throwable $exception) {
			$auditRecorder = $this->auditRecorder instanceof \Closure ? ($this->auditRecorder)() : $this->auditRecorder;
			$auditRecorder?->record(
				sprintf('SSO login failed for provider "%s"', $slug),
				'sso_login_failed',
				'sso_provider',
				$provider->getId(),
				details: [
					'slug' => $slug,
					'reason' => $exception->getMessage(),
				],
				siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
			);
			throw new CustomUserMessageAuthenticationException('Single Sign-On authentication failed.', [], 0, $exception);
		}

		$mfaSatisfied = match ($provider->getMfaBypassMode()) {
			SsoProvider::MFA_BYPASS_ALWAYS => true,
			SsoProvider::MFA_BYPASS_WHEN_IDP_ASSERTS => $assertion->idpAssertedMfa,
			default => false,
		};

		$now = time();
		// Stamp authentication proofs strictly from an IdP-attested auth_time/AuthnInstant
		// so stale or timeless IdP sessions cannot silently re-grant Sudo Mode.
		$proofs = [];
		if (null !== $assertion->authTime) {
			$proofTime = min($assertion->authTime, $now);
			$proofs[AuthenticationMethod::UNSPECIFIED] = $proofTime;
			if ($assertion->idpAssertedMfa) {
				$proofs[AuthenticationMethod::MULTIPLE_FACTORS] = $proofTime;
			}
		}

		$passport = new SelfValidatingPassport(new UserBadge(
			$user->getUserIdentifier(),
			static fn () => $user,
		));
		$passport->setAttribute(AuthPassportAttributes::INTERACTIVE_AUTH, true);
		$passport->setAttribute(AuthPassportAttributes::MFA_SATISFIED_BY_PRIMARY, $mfaSatisfied);
		$passport->setAttribute(AuthPassportAttributes::AUTH_PROOFS, $proofs);

		$auditRecorder = $this->auditRecorder instanceof \Closure ? ($this->auditRecorder)() : $this->auditRecorder;
		$auditRecorder?->record(
			sprintf('SSO login succeeded for provider "%s"', $slug),
			'sso_login_succeeded',
			'sso_provider',
			$provider->getId(),
			details: [
				'user_id' => $user->getId(),
				'protocol' => $provider->getProtocol(),
				'idp_asserted_mfa' => $assertion->idpAssertedMfa,
				'mfa_satisfied' => $mfaSatisfied,
			],
			siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
		);

		return $passport;
	}

	public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
	{
		if ($token instanceof AuthenticationToken && !$token->isAuthenticated()) {
			$response = new RedirectResponse($this->urlGenerator->generate('mfa_challenge'));
			$this->clearSamlNonceCookies($request, $response);

			return $response;
		}

		$target = $this->targetPathStorage->pull() ?? '/';
		$response = new RedirectResponse($target);
		$this->clearSamlNonceCookies($request, $response);

		return $response;
	}

	public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
	{
		if ($request->hasSession()) {
			$request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);
		}

		$response = new RedirectResponse($this->urlGenerator->generate('html_login'));
		$this->clearSamlNonceCookies($request, $response);

		return $response;
	}

	private function clearSamlNonceCookies(Request $request, RedirectResponse $response): void
	{
		if (!str_ends_with($request->getPathInfo(), '/acs')) {
			return;
		}
		$response->headers->clearCookie(SamlClientService::COOKIE_HTTPS, '/', null, true, true, \Symfony\Component\HttpFoundation\Cookie::SAMESITE_NONE);
		$response->headers->clearCookie(SamlClientService::COOKIE_DEV, '/', null, false, true, \Symfony\Component\HttpFoundation\Cookie::SAMESITE_LAX);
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
