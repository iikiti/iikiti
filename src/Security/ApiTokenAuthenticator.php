<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Registry\RouteContextClassifier;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

class ApiTokenAuthenticator extends AbstractAuthenticator
{
	private readonly RouteContextClassifier $routeClassifier;

	public function __construct(
		private ApiTokenRepository $apiTokenRepository,
		private GuestApiTokenManager $guestTokens,
		?RouteContextClassifier $routeClassifier = null,
	) {
		$this->routeClassifier = $routeClassifier ?? new RouteContextClassifier();
	}

	public function supports(Request $request): ?bool
	{
		if ($request->headers->has('X-AUTH-TOKEN')) {
			return true;
		}

		$request->attributes->get(SecurityRequestAttributes::UNSUPPORTED_REASONS)?->add('the request has no X-AUTH-TOKEN header');

		return false;
	}

	public function authenticate(Request $request): Passport
	{
		$apiToken = $request->headers->get('X-AUTH-TOKEN');
		if (null === $apiToken) {
			throw new CustomUserMessageAuthenticationException('No API token provided');
		}
		if (str_starts_with($apiToken, 'guest1.') || str_starts_with($apiToken, 'guest2.')) {
			$guest = $this->guestTokens->decode($apiToken);
			$path = $request->getPathInfo();
			$isPublicRenderPath = $this->routeClassifier->isGuestTokenAllowedPath($path);
			if (null === $guest ||
				!in_array($request->getMethod(), ['GET', 'HEAD'], true) ||
				!$isPublicRenderPath) {
				throw new CustomUserMessageAuthenticationException('Invalid or out-of-scope guest API credential');
			}
			$siteHost = $request->headers->get('X-SITE-HOST');
			if (null === $siteHost || 0 !== strcasecmp($guest->getSiteHost(), $siteHost)) {
				throw new CustomUserMessageAuthenticationException('Guest API credential is scoped to another site');
			}

			return new SelfValidatingPassport(new UserBadge(
				$guest->getUserIdentifier(),
				static fn (): GuestApiUser => $guest,
			));
		}
		if (!str_starts_with($apiToken, ApiToken::TOKEN_PREFIX)) {
			throw new CustomUserMessageAuthenticationException('Invalid API token version');
		}

		$token = $this->apiTokenRepository->findOneBy(['token' => $apiToken]);
		if (null === $token || $token->isExpired()) {
			throw new CustomUserMessageAuthenticationException('Invalid API token');
		}

		$passport = new SelfValidatingPassport(new UserBadge($token->getUser()->getUserIdentifier()));
		$proofs = $token->getAuthenticationProofs();
		if ([] !== $proofs) {
			$passport->setAttribute('iikiti.auth_proofs', $proofs);
		}

		return $passport;
	}

	public function createToken(Passport $passport, string $firewallName): TokenInterface
	{
		$token = parent::createToken($passport, $firewallName);
		$proofs = $passport->getAttribute('iikiti.auth_proofs', []);
		if ($token instanceof PostAuthenticationToken && \is_array($proofs) && [] !== $proofs) {
			$token->setAuthenticationProofs($proofs);
		}

		return $token;
	}

	public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
	{
		return null;
	}

	public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
	{
		$data = [
			'message' => strtr($exception->getMessageKey(), $exception->getMessageData()),
		];

		return new JsonResponse($data, Response::HTTP_UNAUTHORIZED);
	}
}
