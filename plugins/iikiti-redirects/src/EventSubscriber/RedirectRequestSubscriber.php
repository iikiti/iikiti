<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\EventSubscriber;

use iikiti\CMS\Content\Release\Preview\ReleasePreviewContext;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\Template\HttpErrorPageRenderer;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Service\NotFoundMonitorService;
use iikiti\Extension\Redirects\Service\RedirectControllerTargetRegistry;
use iikiti\Extension\Redirects\Service\RedirectManager;
use iikiti\Extension\Redirects\Service\RedirectMatcher;
use iikiti\Extension\Redirects\Service\RedirectPathNormalizer;
use iikiti\Extension\Redirects\Service\RedirectRuleCache;
use iikiti\Extension\Redirects\Service\RedirectSettings;
use iikiti\Extension\Redirects\Service\RedirectValidator;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Evaluates site-scoped redirect rules pre-page (after FirewallListener and
 * Initializer) and records redirect hits and 404 misses asynchronously in
 * `KernelEvents::TERMINATE`.
 */
final readonly class RedirectRequestSubscriber implements EventSubscriberInterface
{
	private const ATTR_HIT_RULE_ID = '_iikiti_redirect_hit_rule_id';
	private const ATTR_NOT_FOUND_PENDING = '_iikiti_redirect_404_pending';

	public function __construct(
		private RedirectPathNormalizer $normalizer,
		private RedirectRuleCache $cache,
		private RedirectMatcher $matcher,
		private RedirectSettings $settings,
		private RedirectManager $redirectManager,
		private NotFoundMonitorService $notFoundMonitor,
		private RedirectControllerTargetRegistry $controllerTargets,
		private PluginActivationChecker $activationChecker,
		private HttpErrorPageRenderer $errorPages,
		private Security $security,
		#[Autowire('%application_role%')]
		private string $applicationRole,
		private ?LoggerInterface $logger = null,
		private ?ReleasePreviewContext $releasePreview = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::REQUEST => ['onKernelRequest', -5],
			KernelEvents::RESPONSE => ['onKernelResponse', -5],
			KernelEvents::TERMINATE => ['onKernelTerminate', -10],
		];
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest() || 'consumer' === $this->applicationRole) {
			return;
		}
		$request = $event->getRequest();
		if (!in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_HEAD], true)) {
			return;
		}
		// Allow authenticated editors to open `?edit` on live pages overridden by a redirect.
		if ($request->query->has('edit') && $this->security->isGranted('ROLE_EDITOR')) {
			return;
		}
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = $site->getId();
		if (null === $siteId || !$this->activationChecker->isActiveForSite(RedirectSettings::PLUGIN_SLUG, $site)) {
			return;
		}

		$normalizedPath = $this->normalizer->normalizeRequestPath($request->getPathInfo());
		if (null === $normalizedPath) {
			return;
		}

		$siteSettings = $this->settings->forSite($site);
		$compiled = $this->cache->getForSite((int) $siteId);
		$match = $this->matcher->match(
			$normalizedPath,
			$request->getQueryString(),
			$compiled,
			$siteSettings['allow_external_targets'],
		);
		if (null === $match) {
			return;
		}

		if (RedirectRule::ACTION_CONTROLLER === $match->actionType) {
			$this->dispatchToController($request, $match);

			return;
		}

		$request->attributes->set(self::ATTR_HIT_RULE_ID, $match->ruleId);

		if (410 === $match->statusCode) {
			$response = $this->errorPages->render(Response::HTTP_GONE);
			$response->headers->set('Cache-Control', 'public, max-age=300');
			$event->setResponse($response);

			return;
		}

		$cacheControl = 301 === $match->statusCode ? 'public, max-age=3600' : 'private, no-store';
		$event->setResponse(new RedirectResponse((string) $match->location, $match->statusCode, [
			'Cache-Control' => $cacheControl,
		]));
	}

	private function dispatchToController(Request $request, \iikiti\Extension\Redirects\Dto\RedirectMatchResult $match): void
	{
		if (null === $match->targetRoute || '' === $match->targetRoute) {
			return;
		}
		$target = $this->controllerTargets->get($match->targetRoute);
		if (null === $target) {
			$this->logger?->warning('Controller target route is no longer eligible; failing closed.', [
				'ruleId' => $match->ruleId,
				'targetRoute' => $match->targetRoute,
			]);

			return;
		}

		$allowedParamNames = [];
		foreach ($target->parameters as $param) {
			$allowedParamNames[$param['name']] = true;
		}

		$resolvedParams = $target->defaults;
		if (null !== $match->controllerParams) {
			foreach ($match->controllerParams as $key => $value) {
				if (str_starts_with($key, '_') || !isset($allowedParamNames[$key])) {
					$this->logger?->warning('Rejected disallowed controller parameter key at runtime.', ['ruleId' => $match->ruleId, 'key' => $key]);

					return;
				}
				$resolvedParams[$key] = $value;
			}
		}

		foreach ($target->parameters as $param) {
			$name = $param['name'];
			if ($param['required'] && (!array_key_exists($name, $resolvedParams) || null === $resolvedParams[$name] || '' === $resolvedParams[$name])) {
				$this->logger?->warning('Missing required controller parameter at runtime.', ['ruleId' => $match->ruleId, 'param' => $name]);

				return;
			}
			if (isset($target->requirements[$name]) && array_key_exists($name, $resolvedParams) && null !== $resolvedParams[$name]) {
				$rawVal = $resolvedParams[$name];
				$strVal = is_bool($rawVal) ? ($rawVal ? '1' : '0') : (is_scalar($rawVal) ? (string) $rawVal : '');
				if (1 !== @preg_match(RedirectValidator::anchorRequirementRegex($target->requirements[$name]), $strVal)) {
					$this->logger?->warning('Controller parameter failed route requirement at runtime.', ['ruleId' => $match->ruleId, 'param' => $name]);

					return;
				}
			}
		}

		// Clear stale route parameter attributes from the originally matched route (e.g. ObjectController's `path`).
		$previousRouteParams = $request->attributes->get('_route_params');
		if (is_array($previousRouteParams)) {
			foreach (array_keys($previousRouteParams) as $oldKey) {
				if (is_string($oldKey) && !str_starts_with($oldKey, '_')) {
					$request->attributes->remove($oldKey);
				}
			}
		}

		$request->attributes->set('_controller', $target->controller);
		$request->attributes->set('_route', $target->routeName);
		$request->attributes->set('_route_params', $resolvedParams);
		if (null !== $target->format) {
			$request->attributes->set('_format', $target->format);
		}
		foreach ($resolvedParams as $k => $v) {
			$request->attributes->set($k, $v);
		}
		$request->attributes->set(self::ATTR_HIT_RULE_ID, $match->ruleId);
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest() || 'consumer' === $this->applicationRole) {
			return;
		}
		if (Response::HTTP_NOT_FOUND !== $event->getResponse()->getStatusCode()) {
			return;
		}
		$request = $event->getRequest();
		if (!in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_HEAD], true)) {
			return;
		}
		if ($request->query->has('edit') && $this->security->isGranted('ROLE_EDITOR')) {
			return;
		}
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = $site->getId();
		if (null === $siteId || !$this->activationChecker->isActiveForSite(RedirectSettings::PLUGIN_SLUG, $site)) {
			return;
		}
		$normalizedPath = $this->normalizer->normalizeRequestPath($request->getPathInfo());
		if (null === $normalizedPath) {
			return;
		}

		$request->attributes->set(self::ATTR_NOT_FOUND_PENDING, [
			'siteId' => (int) $siteId,
			'path' => $normalizedPath,
			'referrer' => $request->headers->get('Referer'),
			'userAgent' => $request->headers->get('User-Agent'),
		]);
	}

	public function onKernelTerminate(TerminateEvent $event): void
	{
		if (true === $this->releasePreview?->isActive()) {
			return;
		}
		$request = $event->getRequest();

		$hitRuleId = $request->attributes->get(self::ATTR_HIT_RULE_ID);
		if (is_int($hitRuleId)) {
			try {
				$this->redirectManager->recordHit($hitRuleId);
			} catch (\Throwable $e) {
				$this->logger?->warning('Failed to record redirect hit.', ['ruleId' => $hitRuleId, 'error' => $e->getMessage()]);
			}
		}

		$notFound = $request->attributes->get(self::ATTR_NOT_FOUND_PENDING);
		if (is_array($notFound) && is_int($notFound['siteId'] ?? null) && is_string($notFound['path'] ?? null)) {
			try {
				$this->notFoundMonitor->recordHit(
					$notFound['siteId'],
					$notFound['path'],
					is_string($notFound['referrer'] ?? null) ? $notFound['referrer'] : null,
					is_string($notFound['userAgent'] ?? null) ? $notFound['userAgent'] : null,
				);
			} catch (\Throwable $e) {
				$this->logger?->warning('Failed to record 404 hit.', ['path' => $notFound['path'], 'error' => $e->getMessage()]);
			}
		}
	}
}
