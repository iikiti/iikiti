<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Http;

use iikiti\Extension\SsoScim\Exception\ScimException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class ScimExceptionListener
{
	#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 50)]
	public function onKernelException(ExceptionEvent $event): void
	{
		$throwable = $event->getThrowable();
		if (!$throwable instanceof ScimException) {
			return;
		}

		$event->setResponse(ScimErrorResponse::fromException($throwable));
	}
}
