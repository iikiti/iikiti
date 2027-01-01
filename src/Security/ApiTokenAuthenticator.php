<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\DeliveryToken;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Security\ApiConnection;
use iikiti\CMS\Registry\RouteContextClassifier;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use iikiti\CMS\Repository\Object\DeliveryTokenRepository;
use iikiti\CMS\Security\ApiConnection\ApiConnectionContext;
use iikiti\CMS\Security\Impersonation\ImpersonationManager;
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
		private ?DeliveryTokenRepository $deliveryTokenRepository = null,
		private ?EntityManagerInterface $entityManager = null,
		private ?ImpersonationManager $impersonationManager = null,
	) {
		$this->routeClassifier = $routeClassifier ?? new RouteContextClassifier();
	}

	public function supports(Request $request): ?bool
	{
		$path = $request->getPathInfo();
		if ('/api/scim/v2' === $path || str_starts_with($path, '/api/scim/v2/')) {
			return false;
		}
		if ($request->headers->has('X-AUTH-TOKEN')) {
			return true;
		}
		if (null !== $this->extractBearerDeliveryToken($request) || null !== $this->extractBearerConnectionToken($request)) {
			return true;
		}

		$request->attributes->get(SecurityRequestAttributes::UNSUPPORTED_REASONS)?->add('the request has no X-AUTH-TOKEN or delivery Bearer header');

		return false;
	}

	public function authenticate(Request $request): Passport
	{
		$bearerDelivery = $this->extractBearerDeliveryToken($request);
		if (null !== $bearerDelivery) {
			return $this->authenticateDeliveryToken($request, $bearerDelivery);
		}

		$bearerConnection = $this->extractBearerConnectionToken($request);
		if (null !== $bearerConnection) {
			return $this->authenticateApiConnection($request, $bearerConnection);
		}

		$apiToken = $request->headers->get('X-AUTH-TOKEN');
		if (null === $apiToken) {
			throw new CustomUserMessageAuthenticationException('No API token provided');
		}
		if (self::isConnectionTokenPrefix($apiToken)) {
			return $this->authenticateApiConnection($request, $apiToken);
		}
		if (str_starts_with($apiToken, DeliveryToken::TOKEN_PREFIX)) {
			return $this->authenticateDeliveryToken($request, $apiToken);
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

		$tokenHash = hash('sha256', $apiToken);
		$token = $this->apiTokenRepository->findOneBy(['tokenHash' => $tokenHash]);
		if (null === $token) {
			// One-time legacy fallback for unmigrated plaintext tokens: upgrade to hash in place.
			$legacy = $this->apiTokenRepository->findOneBy(['token' => $apiToken]);
			if ($legacy instanceof ApiToken && !$legacy->isExpired()) {
				$legacy->setTokenHash($tokenHash);
				$legacy->clearLegacyPlaintextToken();
				$this->entityManager?->flush();
				$token = $legacy;
			}
		}
		if (null === $token || $token->isExpired()) {
			throw new CustomUserMessageAuthenticationException('Invalid API token');
		}

		$passport = new SelfValidatingPassport(new UserBadge($token->getUser()->getUserIdentifier()));
		$impersonationSessionId = $token->getImpersonationSessionId();
		if (null !== $impersonationSessionId) {
			$context = $this->impersonationManager?->resolveActiveSession($impersonationSessionId);
			if (null === $context || (int) $token->getUser()->getId() !== $context->targetUserId) {
				throw new CustomUserMessageAuthenticationException('Impersonation session has expired or ended.');
			}
			$request->attributes->set(ImpersonationManager::REQUEST_ATTRIBUTE, $context);
			$request->attributes->set('_iikiti_restricted_response', true);

			// Never copy authenticationProofs on impersonation tokens so Sudo Mode fails closed.
			return $passport;
		}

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

	private function extractBearerDeliveryToken(Request $request): ?string
	{
		$auth = $request->headers->get('Authorization');
		if (!is_string($auth) || !str_starts_with($auth, 'Bearer ')) {
			return null;
		}
		$token = trim(substr($auth, 7));

		return str_starts_with($token, DeliveryToken::TOKEN_PREFIX) ? $token : null;
	}

	private function extractBearerConnectionToken(Request $request): ?string
	{
		$auth = $request->headers->get('Authorization');
		if (!is_string($auth) || !str_starts_with($auth, 'Bearer ')) {
			return null;
		}
		$token = trim(substr($auth, 7));

		return self::isConnectionTokenPrefix($token) ? $token : null;
	}

	private static function isConnectionTokenPrefix(string $token): bool
	{
		return str_starts_with($token, ApiConnection::PREFIX_API) || str_starts_with($token, ApiConnection::PREFIX_MCP);
	}

	private function authenticateApiConnection(Request $request, string $rawToken): Passport
	{
		if (null === $this->entityManager) {
			throw new CustomUserMessageAuthenticationException('API connection authentication is unavailable.');
		}

		$repo = $this->entityManager->getRepository(ApiConnection::class);
		$connection = $repo->findOneBy(['tokenHash' => hash('sha256', $rawToken)]);
		if (!$connection instanceof ApiConnection || !$connection->isActive()) {
			throw new CustomUserMessageAuthenticationException('Invalid, expired, or revoked API connection token.');
		}

		$path = $request->getPathInfo();
		$isMcp = '/api/mcp' === $path || str_starts_with($path, '/api/mcp/');
		if (!$connection->isChannelAllowed($isMcp)) {
			throw new CustomUserMessageAuthenticationException('This API connection is not permitted on this channel.');
		}

		if (!$connection->isIpAllowed($request->getClientIp())) {
			throw new CustomUserMessageAuthenticationException('Client IP is not permitted for this API connection.');
		}

		if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
			if ($siteId > 0 && !$connection->isSiteAllowed($siteId)) {
				throw new CustomUserMessageAuthenticationException('This API connection is not authorized for the requested site.');
			}
		}

		$owner = $this->entityManager->getRepository(User::class)->find($connection->getOwnerUserId());
		if (!$owner instanceof User) {
			throw new CustomUserMessageAuthenticationException('API connection owner account is unavailable.');
		}

		$connection->touchLastUsed();
		$this->entityManager->flush();

		$request->attributes->set(ApiConnectionContext::REQUEST_ATTRIBUTE, new ApiConnectionContext($connection));

		return new SelfValidatingPassport(new UserBadge($owner->getUserIdentifier(), static fn (): User => $owner));
	}

	private function authenticateDeliveryToken(Request $request, string $rawToken): Passport
	{
		$path = $request->getPathInfo();
		$method = $request->getMethod();
		$isDeliveryPath = str_starts_with($path, '/api/delivery/v1/');
		$isGraphQlPath = '/api/graphql' === $path;

		$allowed = ($isDeliveryPath && in_array($method, ['GET', 'HEAD'], true)) ||
			($isGraphQlPath && in_array($method, ['GET', 'HEAD', 'POST'], true));
		if (!$allowed) {
			throw new CustomUserMessageAuthenticationException('Delivery API token is not permitted for this route or method.');
		}

		if (null === $this->deliveryTokenRepository || !SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw new CustomUserMessageAuthenticationException('Site context is unavailable for delivery token authentication.');
		}

		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			throw new CustomUserMessageAuthenticationException('Invalid site context for delivery token.');
		}

		$token = $this->deliveryTokenRepository->findActiveByHash(hash('sha256', $rawToken), $siteId);
		if (!$token instanceof DeliveryToken) {
			throw new CustomUserMessageAuthenticationException('Invalid, expired, or revoked delivery API token.');
		}

		$deliveryUser = new DeliveryApiUser(
			$siteId,
			$request->getHost(),
			(int) ($token->getId() ?? 0),
		);

		return new SelfValidatingPassport(
			new UserBadge($deliveryUser->getUserIdentifier(), static fn (): DeliveryApiUser => $deliveryUser),
		);
	}
}
