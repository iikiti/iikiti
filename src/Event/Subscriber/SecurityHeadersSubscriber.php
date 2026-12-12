<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use iikiti\CMS\Service\RemoteResponseHeaderResolver;
use iikiti\CMS\Service\ResponseHeaderApplicator;
use iikiti\CMS\Service\ResponseHeaderResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class SecurityHeadersSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private ResponseHeaderResolver $resolver,
		private RemoteResponseHeaderResolver $remote,
		private ResponseHeaderApplicator $applicator,
		private LoggerInterface $logger,
		#[Autowire('%application_role%')]
		private string $applicationRole,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [KernelEvents::RESPONSE => ['onKernelResponse', -10]];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		$request = $event->getRequest();
		if ('dev' === $this->environment && $this->isProfilerRequest($request)) {
			return;
		}
		if ($this->isHealthProbeRequest($request)) {
			$response = $event->getResponse();
			$response->headers->set('X-Content-Type-Options', 'nosniff');
			$response->headers->set('Cache-Control', 'no-store');

			return;
		}
		$internal = RemoteResponseHeaderResolver::PATH === $request->getPathInfo();
		if ($internal && 'consumer' === $this->applicationRole) {
			return;
		}
		$response = $event->getResponse();
		try {
			$result = 'consumer' === $this->applicationRole ?
				$this->remote->resolve($request, $response) :
				$this->resolver->resolve($request, $response, $event->isMainRequest() && !$internal);
			$rules = [];
			foreach ($result['rules'] as $key => $rule) {
				if (is_string($rule['name'] ?? null) && is_string($rule['action'] ?? null)) {
					$normalized = ['name' => $rule['name'], 'action' => $rule['action']];
					if (is_string($rule['value'] ?? null)) {
						$normalized['value'] = $rule['value'];
					}
					$rules[$key] = $normalized;
				}
			}
			$this->applicator->apply($request, $response, $rules, $result['siteMode']);
			$response->setVary($result['vary'], false);
		} catch (\Throwable $exception) {
			$this->logger->error('Response header resolution failed: {error}', ['error' => $exception->getMessage()]);
			if (!$response->isSuccessful()) {
				$response->headers->set('Cache-Control', 'no-store');

				return;
			}
			$event->setResponse(new Response('Response header configuration unavailable.', Response::HTTP_SERVICE_UNAVAILABLE, ['Cache-Control' => 'no-store']));
		}
	}

	private function isHealthProbeRequest(\Symfony\Component\HttpFoundation\Request $request): bool
	{
		$route = $request->attributes->get('_route');
		if (is_string($route) && in_array($route, ['ops_healthz', 'ops_readyz'], true)) {
			return true;
		}

		$path = $request->getPathInfo();

		return '/healthz' === $path || '/readyz' === $path;
	}

	private function isProfilerRequest(\Symfony\Component\HttpFoundation\Request $request): bool
	{
		$route = $request->attributes->get('_route');
		if (is_string($route) && (
			'_profiler' === $route ||
			str_starts_with($route, '_profiler_') ||
			'_wdt' === $route ||
			str_starts_with($route, '_wdt_')
		)) {
			return true;
		}

		$path = $request->getPathInfo();

		return '/_profiler' === $path ||
			str_starts_with($path, '/_profiler/') ||
			'/_wdt' === $path ||
			str_starts_with($path, '/_wdt/');
	}
}
