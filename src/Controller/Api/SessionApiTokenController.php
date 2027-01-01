<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\ApiTokenManager;
use iikiti\CMS\Security\Impersonation\ImpersonationContext;
use iikiti\CMS\Security\Impersonation\ImpersonationManager;
use iikiti\CMS\Security\MfaAuthenticationGate;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final readonly class SessionApiTokenController
{
	public function __construct(
		private Security $security,
		private ApiTokenManager $tokens,
		private MfaAuthenticationGate $mfaGate,
		private ?CsrfTokenManagerInterface $csrfTokens = null,
		private ?ImpersonationManager $impersonationManager = null,
	) {
	}

	#[Route('/api/auth/session-token', name: 'api_auth_session_token', methods: ['POST'], firewall: 'main')]
	public function issue(?Request $request = null): JsonResponse
	{
		if (null !== $request) {
			$secFetchSite = strtolower(trim($request->headers->get('Sec-Fetch-Site', '')));
			if ('' !== $secFetchSite && !in_array($secFetchSite, ['same-origin', 'none'], true)) {
				return new JsonResponse(['error' => 'Cross-origin requests are not allowed.'], Response::HTTP_FORBIDDEN, ['Cache-Control' => 'private, no-store']);
			}
			$origin = trim($request->headers->get('Origin', ''));
			if ('' !== $origin && 0 !== strcasecmp(rtrim($origin, '/'), rtrim($request->getSchemeAndHttpHost(), '/'))) {
				return new JsonResponse(['error' => 'Cross-origin requests are not allowed.'], Response::HTTP_FORBIDDEN, ['Cache-Control' => 'private, no-store']);
			}
		}

		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return new JsonResponse(['error' => 'Authenticated user session required.'], Response::HTTP_UNAUTHORIZED);
		}

		$impersonation = $request?->attributes->get(ImpersonationManager::REQUEST_ATTRIBUTE);
		if ($impersonation instanceof ImpersonationContext) {
			if (null === $this->impersonationManager) {
				return new JsonResponse(
					['error' => 'Impersonation manager unavailable.'],
					Response::HTTP_INTERNAL_SERVER_ERROR,
					['Cache-Control' => 'private, no-store'],
				);
			}

			$session = $request->hasSession() ? $request->getSession() : null;
			$token = $this->impersonationManager->getOrCreateImpersonationApiToken($impersonation, $user, $session);
			$payload = [
				'token' => $token->getToken(),
				'username' => $user->getUsername() ?? '',
				'timeZone' => $user->getTimeZone()?->getId() ?? '',
				'locale' => $user->getPreferredLocale()?->getTag() ?? '',
				'impersonation' => $impersonation->toArray(),
			];
			if (null !== $this->csrfTokens) {
				$payload['logoutCsrfToken'] = $this->csrfTokens->getToken('logout')->getValue();
				$payload['impersonationExitCsrfToken'] = $this->csrfTokens->getToken('impersonation_exit')->getValue();
			}

			return new JsonResponse(
				$payload,
				Response::HTTP_OK,
				['Cache-Control' => 'private, no-store'],
			);
		}

		$authProofs = $this->security->getToken()?->getAuthenticationProofs() ?? [];
		$token = $this->tokens->getOrCreateToken($user, $authProofs);

		$payload = [
			'token' => $token->getToken(),
			'username' => $user->getUsername() ?? '',
			'timeZone' => $user->getTimeZone()?->getId() ?? '',
			'locale' => $user->getPreferredLocale()?->getTag() ?? '',
		];
		if (null !== $this->csrfTokens) {
			$payload['logoutCsrfToken'] = $this->csrfTokens->getToken('logout')->getValue();
			$payload['impersonationActivateCsrfToken'] = $this->csrfTokens->getToken('impersonation_activate')->getValue();
		}

		return new JsonResponse(
			$payload,
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store'],
		);
	}
}
