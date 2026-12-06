<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Security;

use iikiti\CMS\Authentication\AuthPassportAttributes;
use iikiti\CMS\Authentication\Token\AuthenticationToken;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Security\TargetPathStorage;
use iikiti\Extension\MfaWebauthn\MfaWebauthnBundle;
use iikiti\Extension\MfaWebauthn\Service\WebauthnService;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Passwordless discoverable-credential Passkey authenticator on the `main` firewall.
 */
#[AutoconfigureTag('iikiti.main_firewall_authenticator')]
final class WebauthnPasskeyAuthenticator extends AbstractAuthenticator
{
	/** @param WebauthnService|\Closure():WebauthnService $webauthn */
	public function __construct(
		#[AutowireServiceClosure(WebauthnService::class)]
		private readonly WebauthnService|\Closure $webauthn,
		private readonly CsrfTokenManagerInterface $csrfTokens,
		private readonly TargetPathStorage $targetPathStorage,
		private readonly UrlGeneratorInterface $urlGenerator,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function supports(Request $request): bool
	{
		if (!$request->isMethod(Request::METHOD_POST) ||
			'/api/auth/webauthn/login/verify' !== $request->getPathInfo()) {
			return false;
		}

		return null === $this->activationChecker || $this->activationChecker->isActive(MfaWebauthnBundle::PLUGIN_SLUG);
	}

	public function authenticate(Request $request): Passport
	{
		try {
			/** @var array<string, mixed> $payload */
			$payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new CustomUserMessageAuthenticationException('Invalid JSON payload.');
		}

		$csrfToken = $payload['_csrf_token'] ?? $request->headers->get('X-CSRF-Token');
		if (!\is_string($csrfToken) || !$this->csrfTokens->isTokenValid(new CsrfToken('webauthn_login', $csrfToken))) {
			throw new CustomUserMessageAuthenticationException('Invalid CSRF token.');
		}

		$assertion = $payload['assertion'] ?? null;
		if (\is_array($assertion)) {
			$assertion = json_encode($assertion, JSON_THROW_ON_ERROR);
		}
		if (!\is_string($assertion) || '' === trim($assertion)) {
			throw new CustomUserMessageAuthenticationException('Missing WebAuthn assertion.');
		}

		try {
			$webauthn = $this->webauthn instanceof \Closure ? ($this->webauthn)() : $this->webauthn;
			$result = $webauthn->verifyAssertion($assertion, null, $request, true);
		} catch (\Throwable $exception) {
			throw new CustomUserMessageAuthenticationException('Passkey authentication failed.', [], 0, $exception);
		}

		$user = $result->user;
		$passport = new SelfValidatingPassport(new UserBadge(
			$user->getUserIdentifier(),
			static fn () => $user,
		));

		$now = time();
		$proofs = [
			AuthenticationMethod::HARDWARE_KEY => $now,
		];
		if ($result->userVerified) {
			$proofs[AuthenticationMethod::USER_PRESENCE] = $now;
			$proofs[AuthenticationMethod::MULTIPLE_FACTORS] = $now;
		}

		$passport->setAttribute(AuthPassportAttributes::INTERACTIVE_AUTH, true);
		$passport->setAttribute(AuthPassportAttributes::MFA_SATISFIED_BY_PRIMARY, $result->userVerified);
		$passport->setAttribute(AuthPassportAttributes::AUTH_PROOFS, $proofs);

		return $passport;
	}

	public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
	{
		if ($token instanceof AuthenticationToken && !$token->isAuthenticated()) {
			return new JsonResponse([
				'authenticated' => false,
				'mfaRequired' => true,
				'redirectUrl' => $this->urlGenerator->generate('mfa_challenge'),
			], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
		}

		$target = $this->targetPathStorage->pull() ?? '/';

		return new JsonResponse([
			'authenticated' => true,
			'redirectUrl' => $target,
		], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
	}

	public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
	{
		return new JsonResponse([
			'error' => strtr($exception->getMessageKey(), $exception->getMessageData()),
		], Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'private, no-store']);
	}
}
