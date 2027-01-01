<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Mode;

use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Site\SiteStatus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces global and per-site Maintenance / Read-Only Mode on incoming requests.
 *
 * Priority 7 runs immediately after Symfony's FirewallListener (8) so Security::getUser()
 * is populated, and before API Platform's ReadListener (4) / DeserializeListener (2).
 */
final readonly class MaintenanceModeSubscriber implements EventSubscriberInterface
{
	/** @var list<string> */
	private const array DISABLED_BYPASS_PREFIXES = [
		'/api/admin/',
		'/_cp/',
		'/api/auth/',
		'/admin',
		'/healthz',
		'/readyz',
	];

	public function __construct(
		private MaintenanceModeResolver $resolver,
		private MaintenanceResponseFactory $responseFactory,
		#[Autowire('%application_role%')]
		private string $applicationRole = 'api',
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::REQUEST => ['onKernelRequest', 7],
		];
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}
		if ('consumer' === $this->applicationRole) {
			return;
		}

		$request = $event->getRequest();
		$path = $request->getPathInfo();
		if (SiteRegistry::hasCurrent() && SiteStatus::Disabled === SiteRegistry::getCurrent()->getSiteStatus() && !$this->isDisabledBypassPath($path)) {
			if (str_starts_with($path, '/api/') || 'json' === $request->getPreferredFormat()) {
				$event->setResponse(new JsonResponse(['error' => 'Site is currently offline.'], Response::HTTP_SERVICE_UNAVAILABLE));
			} else {
				$event->setResponse(new Response('Site is currently offline.', Response::HTTP_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/plain; charset=UTF-8']));
			}

			return;
		}

		$decision = $this->resolver->evaluate($request);
		if (!$decision->blocked) {
			return;
		}

		$event->setResponse($this->responseFactory->create($request, $decision));
	}

	private function isDisabledBypassPath(string $path): bool
	{
		foreach (self::DISABLED_BYPASS_PREFIXES as $prefix) {
			if (str_starts_with($path, $prefix)) {
				return true;
			}
		}

		return false;
	}
}
