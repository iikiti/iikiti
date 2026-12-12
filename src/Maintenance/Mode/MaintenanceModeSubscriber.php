<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Mode;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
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
		$decision = $this->resolver->evaluate($request);
		if (!$decision->blocked) {
			return;
		}

		$event->setResponse($this->responseFactory->create($request, $decision));
	}
}
