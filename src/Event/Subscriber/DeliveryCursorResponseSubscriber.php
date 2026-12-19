<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Emits `X-Iikiti-Next-Cursor` on paginated Headless Delivery API responses.
 */
final readonly class DeliveryCursorResponseSubscriber implements EventSubscriberInterface
{
	public static function getSubscribedEvents(): array
	{
		return [KernelEvents::RESPONSE => ['onKernelResponse', 0]];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		$cursor = $event->getRequest()->attributes->get('_iikiti_next_cursor');
		if (!is_string($cursor) || '' === $cursor) {
			return;
		}

		$event->getResponse()->headers->set('X-Iikiti-Next-Cursor', $cursor);
	}
}
