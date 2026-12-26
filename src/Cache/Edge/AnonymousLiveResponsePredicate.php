<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared fail-closed anonymity and live-publication predicate used by both
 * EdgeCacheResponseSubscriber and offline-caching marker subscribers.
 *
 * Intentionally excludes site-level edge-cache opt-in toggles and
 * RequestCacheTagCollector so private-device offline caches can evaluate
 * anonymity independently of shared CDN configuration.
 */
final readonly class AnonymousLiveResponsePredicate
{
	public function __construct(
		private ?Security $security = null,
		private ?PublishedContentContext $publishedContext = null,
	) {
	}

	public function isSatisfied(
		Request $request,
		Response $response,
		Site $site,
		bool $allowHead = false,
		bool $rejectAnyRequestCookie = false,
	): bool {
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return false;
		}

		$allowedMethods = $allowHead ? [Request::METHOD_GET, Request::METHOD_HEAD] : [Request::METHOD_GET];
		if (!in_array($request->getMethod(), $allowedMethods, true)) {
			return false;
		}

		if (Response::HTTP_OK !== $response->getStatusCode()) {
			return false;
		}

		if (null !== $this->security?->getUser()) {
			return false;
		}

		if ($request->headers->has('Authorization') || $request->headers->has('X-AUTH-TOKEN')) {
			return false;
		}

		if ($request->hasSession() && $request->getSession()->isStarted()) {
			return false;
		}

		if ($rejectAnyRequestCookie && $request->cookies->count() > 0) {
			return false;
		}

		if ([] !== $response->headers->getCookies()) {
			return false;
		}

		if (
			true === $request->attributes->get('_iikiti_restricted_response') ||
			true === $request->attributes->get('_iikiti_preview_response') ||
			true === $request->attributes->get('_iikiti_editor_mode')
		) {
			return false;
		}

		if (null !== $this->publishedContext && !$this->publishedContext->isLive()) {
			return false;
		}

		return true;
	}
}
