<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Api\ApiSessionTokenProvider;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Clears the cached admin session API token after a fresh authentication so a
 * re-authentication propagates updated RFC 8176 proof timestamps immediately.
 */
#[AsEventListener(event: LoginSuccessEvent::class, dispatcher: 'security.event_dispatcher.main')]
final class SessionApiTokenCacheSubscriber
{
	public function __invoke(LoginSuccessEvent $event): void
	{
		$request = $event->getRequest();
		if (!$request->hasSession()) {
			return;
		}

		$session = $request->getSession();
		if (!$session->isStarted()) {
			return;
		}

		$session->remove(ApiSessionTokenProvider::SESSION_CACHE_KEY);
	}
}
