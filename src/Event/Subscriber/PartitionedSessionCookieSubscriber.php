<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enables PHP 8.5's `session.cookie_partitioned` (CHIPS) on HTTPS requests
 * prior to session start, while keeping it disabled on plain HTTP requests
 * (browsers reject Partitioned cookies without the Secure attribute).
 */
final readonly class PartitionedSessionCookieSubscriber implements EventSubscriberInterface
{
	public function __construct(
		#[Autowire('%env(default::bool:IIKITI_SESSION_COOKIE_PARTITIONED)%')]
		private ?bool $enabled = null,
	) {
	}

	/** @return array<string,array{0:string,1:int}> */
	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::REQUEST => ['onKernelRequest', 192],
		];
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest() || PHP_SESSION_ACTIVE === session_status()) {
			return;
		}

		$partitioned = ($this->enabled ?? true) && $event->getRequest()->isSecure();
		@ini_set('session.cookie_partitioned', $partitioned ? '1' : '0');
	}
}
