<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Converts uncaught {@see EntityImpactConflictException} instances (e.g. from
 * API Platform processors such as ShellProcessor) into structured HTTP 409 responses.
 */
final class EntityImpactConflictExceptionListener
{
	#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
	public function onKernelException(ExceptionEvent $event): void
	{
		$throwable = $event->getThrowable();
		if (!$throwable instanceof EntityImpactConflictException) {
			return;
		}

		$response = new JsonResponse(
			$throwable->toResponsePayload(),
			Response::HTTP_CONFLICT,
		);
		$response->headers->set('Cache-Control', 'private, no-store');
		$event->setResponse($response);
	}
}
