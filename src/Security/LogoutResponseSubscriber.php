<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\EventListener\SessionLogoutListener;

/**
 * Ensures stateful logout returns an HTML redirect to "/" for browser form
 * submissions while returning 204 No Content for JSON/AJAX callers.
 *
 * Replaces `logout.target: /` on the main firewall so Symfony 8.2's default
 * empty-response behavior (`target: null`) is used for API/fetch logouts.
 */
#[AsEventListener(event: LogoutEvent::class, dispatcher: 'security.event_dispatcher.main', after: SessionLogoutListener::class)]
final readonly class LogoutResponseSubscriber
{
	public function __invoke(LogoutEvent $event): void
	{
		$request = $event->getRequest();

		if ('json' === $request->getPreferredFormat() || $request->isXmlHttpRequest()) {
			if (null === $event->getResponse()) {
				$event->setResponse(new Response('', Response::HTTP_NO_CONTENT));
			}

			return;
		}

		$event->setResponse(new RedirectResponse('/'));
	}
}
