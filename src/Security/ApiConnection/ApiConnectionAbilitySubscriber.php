<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\ApiConnection;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces granular ability checks on every API controller request authenticated
 * via a custom `ApiConnection`. Fails closed on unmapped routes.
 */
final readonly class ApiConnectionAbilitySubscriber implements EventSubscriberInterface
{
	public function __construct(
		private RouteAbilityResolver $abilityResolver,
		private AbilityMatcher $abilityMatcher,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::CONTROLLER => ['onKernelController', 0],
		];
	}

	public function onKernelController(ControllerEvent $event): void
	{
		$request = $event->getRequest();
		$context = $request->attributes->get(ApiConnectionContext::REQUEST_ATTRIBUTE);
		if (!$context instanceof ApiConnectionContext) {
			return;
		}

		$path = $request->getPathInfo();
		// MCP transport enforces per-endpoint abilities inside ApiTools / McpApiRequestExecutor.
		if ('/api/mcp' === $path || str_starts_with($path, '/api/mcp/')) {
			return;
		}

		$requiredAbility = $this->abilityResolver->resolveForRequest($request, $event->getController());
		if (null === $requiredAbility) {
			throw new AccessDeniedHttpException('This endpoint is not mapped to an API connection ability.');
		}

		if (!$this->abilityMatcher->matches($context->connection, $requiredAbility)) {
			throw new AccessDeniedHttpException(sprintf('API connection lacks the required ability "%s".', $requiredAbility));
		}
	}
}
