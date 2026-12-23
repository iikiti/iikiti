<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Impersonation;

use iikiti\CMS\Authentication\Token\AuthenticationToken;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Applies active read-only "View As User" impersonation on the stateful `main`
 * firewall (Admin SPA session-token exchange and front-end pages) while
 * restoring the original super-admin token before Symfony's `ContextListener`
 * persists `_security_main` back to the session.
 *
 * Security invariants:
 * - Rejects MFA-pending `AuthenticationToken` sessions so impersonation can
 *   never bypass a pending second-factor challenge.
 * - Preserves the target user's site-scoped roles for the active `SiteRegistry`
 *   site when constructing the synthetic `PostAuthenticationToken`.
 * - Runs at `REQUEST` priority 7 (after `FirewallListener` priority 8), so
 *   `security.yaml` `access_control` rules on `main` evaluate against the real
 *   actor while controllers/voters see the impersonated target.
 */
final readonly class ImpersonationMainFirewallSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private TokenStorageInterface $tokenStorage,
		private ImpersonationManager $impersonationManager,
		private UserRepository $userRepository,
		private MfaAuthenticationGate $mfaGate,
		private SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			// Run right after Symfony's FirewallListener (priority 8).
			KernelEvents::REQUEST => ['onKernelRequest', 7],
			// Run before Symfony's ContextListener::onKernelResponse so the real token is persisted.
			KernelEvents::RESPONSE => ['onKernelResponse', 200],
			KernelEvents::FINISH_REQUEST => ['onKernelFinishRequest', 200],
		];
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$path = $request->getPathInfo();
		if ('/api' === $path || str_starts_with($path, '/api/')) {
			// Only `/api/auth/session-token` runs on the stateful `main` firewall.
			if ('/api/auth/session-token' !== $path) {
				return;
			}
		}

		if (!$request->hasSession()) {
			return;
		}

		$session = $request->getSession();
		if (!$session->isStarted() && !$request->hasPreviousSession()) {
			return;
		}

		$sessionId = $session->get(ImpersonationManager::SESSION_KEY);
		if (!\is_int($sessionId) && (!\is_string($sessionId) || !ctype_digit($sessionId))) {
			return;
		}
		$sessionIdInt = (int) $sessionId;

		$originalToken = $this->tokenStorage->getToken();
		// Never swap an unauthenticated/MFA-pending proxy token into a fully authenticated target token.
		if ($originalToken instanceof AuthenticationToken && !$originalToken->isAuthenticated()) {
			$session->remove(ImpersonationManager::SESSION_KEY);
			$session->remove(ImpersonationManager::API_TOKEN_SESSION_KEY);

			return;
		}

		$actor = $originalToken?->getUser();
		if (!$actor instanceof User || !$this->mfaGate->allowsFullyAuthenticatedUser() || !$this->siteAccessPolicy->isGlobalAdmin($actor)) {
			$session->remove(ImpersonationManager::SESSION_KEY);
			$session->remove(ImpersonationManager::API_TOKEN_SESSION_KEY);

			return;
		}

		$context = $this->impersonationManager->resolveActiveSession($sessionIdInt, (int) ($actor->getId() ?? 0));
		if (null === $context) {
			$session->remove(ImpersonationManager::SESSION_KEY);
			$session->remove(ImpersonationManager::API_TOKEN_SESSION_KEY);

			return;
		}

		$target = $this->userRepository->find($context->targetUserId);
		if (!$target instanceof User || !$target->isActive()) {
			$this->impersonationManager->endSession($sessionIdInt, 'target_deactivated', actorType: 'system');
			$session->remove(ImpersonationManager::SESSION_KEY);
			$session->remove(ImpersonationManager::API_TOKEN_SESSION_KEY);

			return;
		}

		if (SiteRegistry::hasCurrent()) {
			$target->setCurrentSite(SiteRegistry::getCurrent());
		}

		if (!$request->attributes->has(ImpersonationManager::ORIGINAL_TOKEN_ATTRIBUTE)) {
			$request->attributes->set(ImpersonationManager::ORIGINAL_TOKEN_ATTRIBUTE, $originalToken);
		}

		$targetToken = new PostAuthenticationToken($target, 'main', $target->getRoles());
		// Explicitly empty proofs so impersonated sessions can never satisfy Sudo Mode.
		$targetToken->setAuthenticationProofs([]);

		$this->tokenStorage->setToken($targetToken);
		$request->attributes->set(ImpersonationManager::REQUEST_ATTRIBUTE, $context);
		$request->attributes->set('_iikiti_restricted_response', true);
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$this->restoreOriginalToken($event->getRequest());
	}

	public function onKernelFinishRequest(FinishRequestEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$this->restoreOriginalToken($event->getRequest());
	}

	private function restoreOriginalToken(\Symfony\Component\HttpFoundation\Request $request): void
	{
		if (!$request->attributes->has(ImpersonationManager::ORIGINAL_TOKEN_ATTRIBUTE)) {
			return;
		}

		$original = $request->attributes->get(ImpersonationManager::ORIGINAL_TOKEN_ATTRIBUTE);
		$this->tokenStorage->setToken($original instanceof TokenInterface ? $original : null);
	}
}
