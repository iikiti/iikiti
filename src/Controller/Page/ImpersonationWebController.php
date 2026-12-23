<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Page;

use iikiti\CMS\Api\ApiSessionTokenProvider;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\Impersonation\ImpersonationContext;
use iikiti\CMS\Security\Impersonation\ImpersonationManager;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Stateful `main`-firewall endpoints to activate and exit read-only
 * "View As User" impersonation in the browser session (covering both Admin SPA
 * reloads and front-end intranet/section-restricted pages).
 */
#[AsController]
#[Route('/admin/impersonation')]
final readonly class ImpersonationWebController
{
	public function __construct(
		private Security $security,
		private ImpersonationManager $impersonationManager,
		private ApiSessionTokenProvider $apiSessionTokenProvider,
		private CsrfTokenManagerInterface $csrfTokens,
		private MfaAuthenticationGate $mfaGate,
		private SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[Route('/activate', name: 'admin_impersonation_activate', methods: ['POST'], firewall: 'main')]
	public function activate(Request $request): JsonResponse
	{
		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return new JsonResponse(['error' => 'Fully authenticated session required.'], Response::HTTP_UNAUTHORIZED);
		}
		if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return new JsonResponse(['error' => 'Global ROLE_SUPER_ADMIN privileges required.'], Response::HTTP_FORBIDDEN);
		}

		$contentType = strtolower($request->headers->get('Content-Type', ''));
		if (!str_contains($contentType, 'application/json')) {
			return new JsonResponse(['error' => 'Content-Type must be application/json.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
		}

		$submittedCsrf = $request->headers->get('X-CSRF-TOKEN', '');
		if (!$this->csrfTokens->isTokenValid(new CsrfToken('impersonation_activate', $submittedCsrf))) {
			return new JsonResponse(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
		}

		$decoded = json_decode($request->getContent(), true);
		$activationToken = \is_array($decoded) && \is_string($decoded['activationToken'] ?? null) ?
			trim($decoded['activationToken']) :
			'';

		if ('' === $activationToken) {
			return new JsonResponse(['error' => 'activationToken is required.'], Response::HTTP_BAD_REQUEST);
		}

		$context = $this->impersonationManager->verifyActivationToken($activationToken, $user);
		if (null === $context) {
			return new JsonResponse(['error' => 'Invalid, already used, or expired impersonation activation token.'], Response::HTTP_FORBIDDEN);
		}

		if ($request->hasSession()) {
			$session = $request->getSession();
			$session->set(ImpersonationManager::SESSION_KEY, $context->sessionId);
			$session->remove(ImpersonationManager::API_TOKEN_SESSION_KEY);
			$session->remove(ApiSessionTokenProvider::SESSION_CACHE_KEY);
		}
		$this->apiSessionTokenProvider->invalidateCachedToken($request, $request->getHost());

		return new JsonResponse(
			['activated' => true, 'impersonation' => $context->toArray()],
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store'],
		);
	}

	#[Route('/exit', name: 'admin_impersonation_exit', methods: ['POST'], firewall: 'main')]
	public function exit(Request $request): Response
	{
		$csrfField = $request->request->getString('_csrf_token');
		$submittedToken = '' !== $csrfField ? $csrfField : $request->headers->get('X-CSRF-TOKEN', '');
		if (!$this->csrfTokens->isTokenValid(new CsrfToken('impersonation_exit', $submittedToken))) {
			if (str_contains($request->headers->get('Accept', ''), 'application/json')) {
				return new JsonResponse(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
			}

			return new RedirectResponse('/admin#/security/permissions-debug');
		}

		$sessionId = null;
		$attr = $request->attributes->get(ImpersonationManager::REQUEST_ATTRIBUTE);
		if ($attr instanceof ImpersonationContext) {
			$sessionId = $attr->sessionId;
		} elseif ($request->hasSession()) {
			$raw = $request->getSession()->get(ImpersonationManager::SESSION_KEY);
			if (\is_int($raw) || (\is_string($raw) && ctype_digit($raw))) {
				$sessionId = (int) $raw;
			}
		}

		if (null !== $sessionId && $sessionId > 0) {
			$this->impersonationManager->endSession($sessionId, 'manual_exit');
		}

		if ($request->hasSession()) {
			$session = $request->getSession();
			$session->remove(ImpersonationManager::SESSION_KEY);
			$session->remove(ImpersonationManager::API_TOKEN_SESSION_KEY);
			$session->remove(ApiSessionTokenProvider::SESSION_CACHE_KEY);
		}
		$this->apiSessionTokenProvider->invalidateCachedToken($request, $request->getHost());

		if (str_contains($request->headers->get('Accept', ''), 'application/json')) {
			return new JsonResponse(['exited' => true], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
		}

		return new RedirectResponse('/admin#/security/permissions-debug');
	}
}
