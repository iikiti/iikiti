<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Listener;

use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\Sanitizer\AttributeSanitizer;
use iikiti\Extension\Telemetry\TelemetryGate;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Records http.server.request.duration for main HTTP requests.
 */
final class HttpServerMetricsListener implements ResetInterface
{
	private ?int $startedAtNs = null;

	public function __construct(
		private readonly TelemetryGate $gate,
		private readonly Instruments $instruments,
		private readonly TelemetryConfig $config,
		private readonly AttributeSanitizer $sanitizer = new AttributeSanitizer(),
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'api',
	) {
	}

	#[AsEventListener(event: KernelEvents::REQUEST, priority: 4096)]
	public function onRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest() || !$this->gate->isEnabled()) {
			return;
		}

		$this->startedAtNs = hrtime(true);
	}

	#[AsEventListener(event: KernelEvents::TERMINATE, priority: -1024)]
	public function onTerminate(TerminateEvent $event): void
	{
		if (null === $this->startedAtNs || !$event->isMainRequest() || !$this->gate->isEnabled()) {
			return;
		}

		$durationSec = max(0.0, (hrtime(true) - $this->startedAtNs) / 1_000_000_000);
		$this->startedAtNs = null;

		$request = $event->getRequest();
		$route = $request->attributes->get('_route');

		$attrs = [
			'http.request.method' => $this->sanitizer->normalizeHttpMethod($request->getMethod()),
			'http.route' => is_string($route) && '' !== $route ? $route : 'unmatched',
			'http.response.status_code' => $event->getResponse()->getStatusCode(),
		];

		if ($this->config->siteAttributeEnabled && 'consumer' !== $this->applicationRole && SiteRegistry::hasCurrent()) {
			$siteId = SiteRegistry::getCurrent()->getId();
			if (null !== $siteId) {
				$attrs['iikiti.site_id'] = (string) $siteId;
			}
		}

		$this->instruments->httpServerDuration()->record($durationSec, $attrs);
	}

	public function reset(): void
	{
		$this->startedAtNs = null;
	}
}
