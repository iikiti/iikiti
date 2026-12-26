<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use iikiti\CMS\Cache\Edge\AnonymousLiveResponsePredicate;
use iikiti\CMS\Cache\Edge\CacheTagHeaderFormat;
use iikiti\CMS\Cache\Edge\CdnPurgerRegistry;
use iikiti\CMS\Cache\Edge\EdgeCacheSettings;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Emits edge/CDN Cache-Control, tag headers, and body-hash ETags for
 * opt-in, anonymous, publicly live responses. Fails closed on every guard.
 */
final readonly class EdgeCacheResponseSubscriber implements EventSubscriberInterface
{
	public const string CANDIDATE_ATTRIBUTE = '_iikiti_edge_candidate';
	public const string ALLOWED_QUERY_PARAMS_ATTRIBUTE = '_iikiti_edge_allowed_query_params';
	private const string ELIGIBLE_ATTRIBUTE = '_iikiti_edge_eligible';
	private const string CSP_HASH_MODE_ATTRIBUTE = '_iikiti_edge_csp_hash_mode';
	private const string CSP_HASH_FAILED_ATTRIBUTE = '_iikiti_edge_csp_hash_failed';

	private AnonymousLiveResponsePredicate $anonymousLivePredicate;

	public function __construct(
		private RequestCacheTagCollector $requestCacheTags,
		private CacheTag $cacheTag,
		private CdnPurgerRegistry $purgerRegistry,
		?Security $security = null,
		?PublishedContentContext $publishedContext = null,
		?AnonymousLiveResponsePredicate $anonymousLivePredicate = null,
	) {
		$this->anonymousLivePredicate = $anonymousLivePredicate ?? new AnonymousLiveResponsePredicate($security, $publishedContext);
	}

	public static function getSubscribedEvents(): array
	{
		return [
			// Run after OutputParser (0) and before SecurityHeadersSubscriber (-10).
			KernelEvents::RESPONSE => [
				['onKernelResponsePreCsp', -5],
				['onKernelResponseFinalize', -20],
			],
		];
	}

	public function onKernelResponsePreCsp(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$response = $event->getResponse();
		$site = $this->resolveSite();
		if (null === $site) {
			return;
		}

		$settings = EdgeCacheSettings::fromSite($site);
		if (!$this->isEligible($request, $response, $site, $settings)) {
			return;
		}

		$request->attributes->set(self::ELIGIBLE_ATTRIBUTE, true);
		if (str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'text/html')) {
			$request->attributes->set(self::CSP_HASH_MODE_ATTRIBUTE, true);
		}
	}

	public function onKernelResponseFinalize(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$response = $event->getResponse();
		if (true !== $request->attributes->get(self::ELIGIBLE_ATTRIBUTE)) {
			return;
		}
		if (true === $request->attributes->get(self::CSP_HASH_FAILED_ATTRIBUTE)) {
			return;
		}
		if ([] !== $response->headers->getCookies()) {
			return;
		}

		$site = $this->resolveSite();
		if (null === $site || null === $site->getId()) {
			return;
		}

		$settings = EdgeCacheSettings::fromSite($site);
		$snapshot = $this->requestCacheTags->snapshot();
		if (!$snapshot->cacheable) {
			return;
		}

		$sMaxAge = null !== $snapshot->maxAge ? min($settings->sMaxAge, $snapshot->maxAge) : $settings->sMaxAge;
		$cacheControl = sprintf(
			'public, max-age=0, s-maxage=%d, stale-while-revalidate=%d, stale-if-error=%d',
			$sMaxAge,
			$settings->staleWhileRevalidate,
			$settings->staleIfError,
		);
		$response->headers->set('Cache-Control', $cacheControl);
		$response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
		$response->setVary(['Accept', 'Accept-Encoding', 'X-Forwarded-Proto'], replace: false);

		$siteTag = $this->cacheTag->site($site->getId());
		$tags = $snapshot->tags;
		if (!in_array($siteTag, $tags, true)) {
			$tags[] = $siteTag;
		}

		$formats = $this->resolveActiveFormats($settings);
		foreach ($formats as $format) {
			$headerName = $format->headerName();
			$headerValue = $format->formatHeaderValue($tags, $siteTag);
			if (null !== $headerName && null !== $headerValue) {
				$response->headers->set($headerName, $headerValue);
			}
			$controlHeader = $format->controlHeaderName();
			if (null !== $controlHeader) {
				$response->headers->set($controlHeader, sprintf(
					'max-age=%d, stale-while-revalidate=%d, stale-if-error=%d',
					$sMaxAge,
					$settings->staleWhileRevalidate,
					$settings->staleIfError,
				));
			}
		}

		if (!$response instanceof StreamedResponse && !$response instanceof BinaryFileResponse) {
			$content = $response->getContent();
			if (is_string($content)) {
				$response->setEtag(hash('sha256', $content));
				$response->isNotModified($request);
			}
		}
	}

	private function isEligible(Request $request, Response $response, Site $site, EdgeCacheSettings $settings): bool
	{
		if (true !== $request->attributes->get(self::CANDIDATE_ATTRIBUTE)) {
			return false;
		}
		if (!$settings->enabled) {
			return false;
		}
		if (!$this->hasAllowedQueryString($request)) {
			return false;
		}
		if (!$this->anonymousLivePredicate->isSatisfied($request, $response, $site, allowHead: true, rejectAnyRequestCookie: true)) {
			return false;
		}
		if (!$this->requestCacheTags->snapshot()->cacheable) {
			return false;
		}
		if ($settings->requireCspNonce && str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'text/html')) {
			return false;
		}

		return true;
	}

	private function hasAllowedQueryString(Request $request): bool
	{
		$queryParams = array_keys($request->query->all());
		if ([] === $queryParams) {
			return true;
		}

		$allowed = $request->attributes->get(self::ALLOWED_QUERY_PARAMS_ATTRIBUTE);
		if (!is_array($allowed)) {
			return false;
		}

		foreach ($queryParams as $param) {
			if (!in_array($param, $allowed, true)) {
				return false;
			}
		}

		return true;
	}

	private function resolveSite(): ?Site
	{
		return SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
	}

	/** @return list<CacheTagHeaderFormat> */
	private function resolveActiveFormats(EdgeCacheSettings $settings): array
	{
		$formats = [];
		foreach ($settings->enabledPurgers() as $entry) {
			$provider = $entry['provider'];
			if (!$this->purgerRegistry->has($provider)) {
				continue;
			}
			$format = $this->purgerRegistry->get($provider)->tagHeaderFormat($entry['config']);
			if (CacheTagHeaderFormat::None !== $format) {
				$formats[$format->value] = $format;
			}
		}

		return array_values($formats);
	}
}
