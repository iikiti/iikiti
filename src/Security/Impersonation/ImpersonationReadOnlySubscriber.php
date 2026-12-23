<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Impersonation;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces strictly read-only semantics (`GET`/`HEAD` plus exit, token
 * exchange, and logout routes) whenever a request carries an active
 * {@see ImpersonationContext}.
 */
final readonly class ImpersonationReadOnlySubscriber implements EventSubscriberInterface
{
	/** @var list<string> */
	private const array ALLOWED_MUTATION_ROUTES = [
		'api_admin_impersonation_exit',
		'admin_impersonation_exit',
		'api_auth_session_token',
		'html_logout',
	];

	public static function getSubscribedEvents(): array
	{
		return [
			// Run immediately after ImpersonationMainFirewallSubscriber (7) and ApiTokenAuthenticator (8).
			KernelEvents::REQUEST => ['onKernelRequest', 6],
		];
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$context = $request->attributes->get(ImpersonationManager::REQUEST_ATTRIBUTE);
		if (!$context instanceof ImpersonationContext) {
			return;
		}

		$method = $request->getMethod();
		if ('GET' === $method || 'HEAD' === $method) {
			return;
		}

		$route = $request->attributes->get('_route');
		if (\is_string($route) && \in_array($route, self::ALLOWED_MUTATION_ROUTES, true)) {
			return;
		}

		$path = $request->getPathInfo();
		if ('/api' === $path || str_starts_with($path, '/api/')) {
			$event->setResponse(new JsonResponse(
				[
					'error' => 'Impersonation sessions are strictly read-only.',
					'code' => 'impersonation_read_only',
				],
				Response::HTTP_FORBIDDEN,
			));

			return;
		}

		throw new AccessDeniedHttpException('Impersonation sessions are strictly read-only.');
	}
}
