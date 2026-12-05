<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\EventSubscriber;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationRegistry;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\ConsentManagement\Filter\ConsentResponseFilter;
use iikiti\Extension\ConsentManagement\Service\ConsentService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Low-priority kernel.response subscriber (-900, running on ALL response types
 * before Symfony's SessionListener at -1000) that strips non-consented
 * Set-Cookie headers.
 */
final readonly class ConsentCookieEnforcementSubscriber implements EventSubscriberInterface
{
	/** @var list<string> Exact strictly-necessary core cookie names */
	private const STRICTLY_NECESSARY_COOKIES = [
		'PHPSESSID',
		'REMEMBERME',
		ConsentService::SESSION_COOKIE_NAME,
		'MOCKSESSID',
		'iikiti_csrf',
	];

	public function __construct(
		private ConsentGateInterface $consentGate,
		private ConsentDeclarationRegistry $declarationRegistry,
		private ?ConsentService $consentService = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::RESPONSE => ['onKernelResponse', -900],
		];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		$request = $event->getRequest();
		$isAudited = true === $request->attributes->get(ConsentResponseFilter::AUDIT_SUBREQUEST_ATTRIBUTE);
		if ((!$event->isMainRequest() && !$isAudited) || !SiteRegistry::hasCurrent()) {
			return;
		}

		$site = SiteRegistry::getCurrent();
		if (!$this->consentGate->isEnforcedForSite($site)) {
			return;
		}

		$response = $event->getResponse();
		$cookies = $response->headers->getCookies();
		if ([] === $cookies) {
			return;
		}

		$blockingMode = 'balanced';
		if (null !== $this->consentService) {
			$ctx = $this->consentService->resolveGroupContext($site);
			$blockingMode = (string) ($ctx['config']['blocking_mode'] ?? 'balanced');
		}
		if ('audit_only' === $blockingMode) {
			return;
		}

		$decision = $this->consentGate->resolveDecision($request, $site);

		foreach ($cookies as $cookie) {
			$name = $cookie->getName();
			if (in_array($name, self::STRICTLY_NECESSARY_COOKIES, true)) {
				continue;
			}

			$declared = $this->declarationRegistry->matchCookie($name);
			if (null === $declared) {
				// Fail closed on undeclared cookies in strict mode.
				if ('strict' === $blockingMode) {
					$response->headers->removeCookie($name, $cookie->getPath(), $cookie->getDomain());
				}
				continue;
			}

			if (ConsentCategory::NECESSARY === $declared->category) {
				continue;
			}

			$allowed = null !== $declared->serviceKey ?
				$decision->isServiceAllowed($declared->serviceKey, $declared->category) :
				$decision->isCategoryAllowed($declared->category);

			if (!$allowed) {
				$response->headers->removeCookie($name, $cookie->getPath(), $cookie->getDomain());
			}
		}
	}
}
