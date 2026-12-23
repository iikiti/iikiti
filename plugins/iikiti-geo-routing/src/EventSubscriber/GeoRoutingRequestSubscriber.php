<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\EventSubscriber;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Geo\GeoResolverInterface;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\GeoRouting\Entity\GeoRoutingRule;
use iikiti\Extension\GeoRouting\GeoRoutingBundle;
use iikiti\Extension\GeoRouting\Service\GeoRuleCache;
use iikiti\Extension\GeoRouting\Service\GeoRuleMatcher;
use iikiti\Extension\GeoRouting\Service\GeoSiteSettings;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Evaluates server-side `redirect` and `block` geo-routing rules.
 *
 * Ordered at priority -10 so it runs *after* Initializer (30),
 * FirewallRequestSubscriber, and RedirectRequestSubscriber (-5).
 *
 * Security invariants:
 * - `ACTION_BLOCK` is enforced on ALL HTTP methods and cannot be bypassed with
 *   `?geo_no_redirect=1` or `iikiti_geo_no_redirect=1`.
 * - `ACTION_REDIRECT` applies only to `GET`/`HEAD` and respects opt-out.
 *
 * Edge-cache invariant: returns immediately *without* calling
 * `RequestCacheTagCollector::markUncacheable()` when no active server-side
 * redirect/block rules exist for the site.
 */
final readonly class GeoRoutingRequestSubscriber implements EventSubscriberInterface
{
	/** @var list<string> */
	private const array EXCLUDED_PREFIXES = [
		'/admin',
		'/api',
		'/login',
		'/logout',
		'/mfa',
		'/_editor',
		'/_preview',
		'/_release-preview',
		'/_firewall',
		'/_privacy',
		'/_fragments',
		'/_iikiti',
		'/_profiler',
		'/_wdt',
		'/healthz',
		'/readyz',
		'/plugin-assets',
		'/robots.txt',
		'/sitemap.xml',
	];

	public function __construct(
		private GeoResolverInterface $geoResolver,
		private GeoRuleCache $ruleCache,
		private GeoRuleMatcher $matcher,
		private GeoSiteSettings $siteSettings,
		private PluginActivationChecker $activationChecker,
		private RequestCacheTagCollector $cacheTagCollector,
		#[Autowire('%application_role%')]
		private string $applicationRole = 'api',
		private ?Security $security = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::REQUEST => ['onKernelRequest', -10],
		];
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest() || 'consumer' === $this->applicationRole) {
			return;
		}

		$request = $event->getRequest();
		$path = $request->getPathInfo();
		foreach (self::EXCLUDED_PREFIXES as $prefix) {
			if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
				return;
			}
		}

		if ($request->query->has('edit') && true === $this->security?->isGranted('ROLE_EDITOR')) {
			return;
		}

		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = $site->getId();
		if (null === $siteId || !$this->activationChecker->isActiveForSite(GeoRoutingBundle::PLUGIN_SLUG, $site)) {
			return;
		}

		$settings = $this->siteSettings->forSite($site);
		if (!$settings['serverRoutingEnabled']) {
			return;
		}

		foreach ($settings['excludedPaths'] as $excluded) {
			if ($path === $excluded || str_starts_with($path, rtrim($excluded, '/').'/')) {
				return;
			}
		}

		$siteIdInt = (int) $siteId;
		$compiled = $this->ruleCache->getCompiledForSite($siteIdInt);
		$hasServerRules = false;
		foreach ($compiled as $rule) {
			if (GeoRoutingRule::ACTION_REDIRECT === $rule['actionType'] || GeoRoutingRule::ACTION_BLOCK === $rule['actionType']) {
				$hasServerRules = true;
				break;
			}
		}
		if (!$hasServerRules) {
			// No server-side redirect/block rules: keep HTML edge-cacheable.
			return;
		}

		// Fail closed on edge caching once server-side geo branching is active.
		$this->cacheTagCollector->markUncacheable('geo_routing_server_rules');

		$geo = $this->geoResolver->resolve($request);
		if ($geo->isEmpty()) {
			return;
		}

		$isSafeMethod = in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_HEAD], true);
		$allowRedirect = $isSafeMethod &&
			'1' !== $request->query->get('geo_no_redirect') &&
			'1' !== $request->cookies->get('iikiti_geo_no_redirect');

		$allowedActions = $allowRedirect ?
			[GeoRoutingRule::ACTION_REDIRECT, GeoRoutingRule::ACTION_BLOCK] :
			[GeoRoutingRule::ACTION_BLOCK];

		$match = $this->matcher->match($compiled, $path, $geo, $allowedActions);
		if (null === $match) {
			return;
		}

		if (GeoRoutingRule::ACTION_BLOCK === $match['actionType']) {
			$status = in_array($match['statusCode'], GeoRoutingRule::VALID_BLOCK_STATUS_CODES, true) ? $match['statusCode'] : Response::HTTP_UNAVAILABLE_FOR_LEGAL_REASONS;
			$event->setResponse(new Response('Content is not available in your region.', $status, [
				'Cache-Control' => 'private, no-store',
				'Content-Type' => 'text/plain; charset=UTF-8',
				'X-Robots-Tag' => 'noindex',
			]));
			$this->dispatchMatchedTrigger($siteIdInt, $match, $geo->toPublicArray(), $path);

			return;
		}

		$targetUrl = is_string($match['targetUrl'] ?? null) ? $match['targetUrl'] : '';
		if ('' === $targetUrl || $this->wouldLoop($request, $targetUrl)) {
			return;
		}

		if (true === ($match['preserveQueryString'] ?? true) && null !== ($qs = $request->getQueryString()) && '' !== $qs) {
			$separator = str_contains($targetUrl, '?') ? '&' : '?';
			$targetUrl .= $separator.$qs;
		}

		$status = in_array($match['statusCode'], GeoRoutingRule::VALID_REDIRECT_STATUS_CODES, true) ? $match['statusCode'] : Response::HTTP_FOUND;
		$event->setResponse(new RedirectResponse($targetUrl, $status, [
			'Cache-Control' => 'private, no-store',
			'X-Robots-Tag' => 'noindex',
		]));
		$this->dispatchMatchedTrigger($siteIdInt, $match, $geo->toPublicArray(), $path);
	}

	private function wouldLoop(Request $request, string $targetUrl): bool
	{
		if (str_starts_with($targetUrl, '/')) {
			$targetPath = UriHelper::extractPath($targetUrl) ?? $targetUrl;

			return rtrim($targetPath, '/') === rtrim($request->getPathInfo(), '/');
		}

		$url = UriHelper::parseAbsoluteAuthorityUrl($targetUrl, allowedSchemes: ['http', 'https']);
		if (null === $url) {
			return true;
		}
		$targetHost = $url->getUnicodeHost() ?? '';
		$targetPath = $url->getPath();
		if ('' === $targetPath) {
			$targetPath = '/';
		}

		return '' !== $targetHost &&
			0 === strcasecmp($targetHost, $request->getHost()) &&
			rtrim($targetPath, '/') === rtrim($request->getPathInfo(), '/');
	}

	/**
	 * @param array<string, mixed>                                                                     $match
	 * @param array{country: ?string, region: ?string, continent: ?string, isEu: bool, source: string} $geoArray
	 */
	private function dispatchMatchedTrigger(int $siteId, array $match, array $geoArray, string $urlPath): void
	{
		if (null === $this->pipelineDispatcher) {
			return;
		}

		try {
			$this->pipelineDispatcher->dispatch($siteId, 'geo.routing_matched', [
				'siteId' => $siteId,
				'ruleId' => (int) ($match['id'] ?? 0),
				'actionType' => (string) ($match['actionType'] ?? ''),
				'country' => $geoArray['country'],
				'region' => $geoArray['region'],
				'continent' => $geoArray['continent'],
				'urlPath' => $urlPath,
			]);
		} catch (\Throwable $exception) {
			$this->logger?->warning('Failed to dispatch geo.routing_matched pipeline trigger.', [
				'error' => $exception->getMessage(),
			]);
		}
	}
}
