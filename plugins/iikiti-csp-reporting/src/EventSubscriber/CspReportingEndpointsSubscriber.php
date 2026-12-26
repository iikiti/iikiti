<?php

declare(strict_types=1);

namespace iikiti\Extension\CspReporting\EventSubscriber;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\CspReporting\Security\CspReportingDirectiveContributor;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Emits the W3C Reporting API v1 `Reporting-Endpoints` HTTP response header so
 * browsers honor `report-to csp-endpoint` directives on HTTPS responses.
 */
final readonly class CspReportingEndpointsSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::RESPONSE => ['onKernelResponse', -15],
		];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$response = $event->getResponse();

		$statusCode = $response->getStatusCode();
		if ($statusCode < 200 || $statusCode >= 400) {
			return;
		}

		$route = (string) $request->attributes->get('_route', '');
		if (str_starts_with($route, '_profiler') || str_starts_with($route, '_wdt')) {
			return;
		}

		if (!$request->isSecure()) {
			return;
		}

		if (null !== $this->activationChecker && !$this->activationChecker->isActive('iikiti-csp-reporting')) {
			return;
		}

		$host = '';
		if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$rawDomain = SiteRegistry::getCurrent()->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
			if (is_string($rawDomain) && '' !== trim($rawDomain)) {
				$cleaned = (string) preg_replace('#^https?://#i', '', trim($rawDomain));
				$host = rtrim(explode('/', $cleaned, 2)[0], '/');
			}
		}
		if ('' === $host) {
			$host = trim($request->getHttpHost());
		}
		if ('' === $host || 1 !== preg_match('/^[a-zA-Z0-9.\-:\[\]]+$/', $host)) {
			return;
		}

		$endpointEntry = sprintf('%s="https://%s/api/internal/csp-reports"', CspReportingDirectiveContributor::ENDPOINT_NAME, $host);
		$existing = trim($response->headers->get('Reporting-Endpoints', ''));

		if ('' === $existing) {
			$response->headers->set('Reporting-Endpoints', $endpointEntry);

			return;
		}

		if (str_contains($existing, CspReportingDirectiveContributor::ENDPOINT_NAME.'=')) {
			return;
		}

		$response->headers->set('Reporting-Endpoints', $existing.', '.$endpointEntry);
	}
}
