<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces per-site `delivery.corsAllowedOrigins` on `/api/delivery/v1/*` and
 * `/api/graphql` with exact origin matching, `Vary: Origin`, and safe preflight
 * handling.
 */
final readonly class DeliveryCorsSubscriber implements EventSubscriberInterface
{
	private const string ALLOW_HEADERS = 'Authorization, Content-Type, X-Iikiti-Preview-Token, X-SITE-HOST';
	private const string EXPOSE_HEADERS = 'Link, X-Iikiti-Next-Cursor';

	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::REQUEST => ['onKernelRequest', 250],
			KernelEvents::RESPONSE => ['onKernelResponse', 0],
		];
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}
		$request = $event->getRequest();
		if ('OPTIONS' !== $request->getMethod() || !$this->isDeliveryPath($request->getPathInfo())) {
			return;
		}

		$origin = $this->resolveAllowedOrigin($request->headers->get('Origin'));
		if (null === $origin) {
			return;
		}

		$response = new Response('', Response::HTTP_NO_CONTENT);
		$this->applyCorsHeaders($response, $origin);
		$response->headers->set('Access-Control-Allow-Methods', 'GET, HEAD, POST, OPTIONS');
		$response->headers->set('Access-Control-Max-Age', '3600');
		$event->setResponse($response);
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}
		$request = $event->getRequest();
		if (!$this->isDeliveryPath($request->getPathInfo())) {
			return;
		}

		$origin = $this->resolveAllowedOrigin($request->headers->get('Origin'));
		if (null === $origin) {
			return;
		}

		$this->applyCorsHeaders($event->getResponse(), $origin);
	}

	private function isDeliveryPath(string $path): bool
	{
		return str_starts_with($path, '/api/delivery/v1/') || '/api/graphql' === $path;
	}

	private function resolveAllowedOrigin(?string $rawOrigin): ?string
	{
		if (null === $rawOrigin || '' === trim($rawOrigin)) {
			return null;
		}
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return null;
		}

		$delivery = SiteRegistry::getCurrent()->getConfiguration()->get('delivery');
		$allowed = is_array($delivery) && is_array($delivery['corsAllowedOrigins'] ?? null) ?
			$delivery['corsAllowedOrigins'] :
			[];
		if ([] === $allowed) {
			return null;
		}

		$origin = rtrim(trim($rawOrigin), '/');
		foreach ($allowed as $candidate) {
			if (is_string($candidate) && rtrim(trim($candidate), '/') === $origin) {
				return $origin;
			}
		}

		return null;
	}

	private function applyCorsHeaders(Response $response, string $origin): void
	{
		$response->headers->set('Access-Control-Allow-Origin', $origin);
		$response->headers->set('Access-Control-Allow-Headers', self::ALLOW_HEADERS);
		$response->headers->set('Access-Control-Expose-Headers', self::EXPOSE_HEADERS);
		$response->setVary('Origin', false);
	}
}
