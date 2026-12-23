<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Impersonation;

use iikiti\CMS\Entity\Object\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\EventListener\SessionLogoutListener;

/**
 * Terminates any active read-only "View As User" impersonation sessions when
 * the real user logs out and clears the impersonation session key.
 */
#[AsEventListener(event: LogoutEvent::class, method: 'onLogout', dispatcher: 'security.event_dispatcher.main', before: SessionLogoutListener::class)]
final readonly class ImpersonationLogoutSubscriber
{
	public function __construct(
		private ImpersonationManager $impersonationManager,
	) {
	}

	public function onLogout(LogoutEvent $event): void
	{
		$request = $event->getRequest();
		$sessionId = null;
		if ($request->hasSession() && ($request->hasPreviousSession() || $request->getSession()->isStarted())) {
			$raw = $request->getSession()->get(ImpersonationManager::SESSION_KEY);
			if (\is_int($raw) || (\is_string($raw) && ctype_digit($raw))) {
				$sessionId = (int) $raw;
			}
			$request->getSession()->remove(ImpersonationManager::SESSION_KEY);
		}

		$user = $event->getToken()?->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			$this->impersonationManager->endAllForActor((int) $user->getId(), 'logout');
		} elseif (null !== $sessionId && $sessionId > 0) {
			$this->impersonationManager->endSession($sessionId, 'logout');
		}
	}
}
