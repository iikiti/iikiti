<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall;

use iikiti\CMS\Event\Subscriber\BatchCacheDisablerSubscriber;
use iikiti\CMS\Mcp\McpRuntimeGuardSubscriber;
use iikiti\CMS\Security\Firewall\Dos\FirewallAnomalyDetector;
use iikiti\CMS\Security\Firewall\Dos\FirewallAutoBanManager;
use iikiti\CMS\Security\Firewall\RateLimit\FirewallRateLimitContext;
use iikiti\CMS\Security\Firewall\RateLimit\FirewallRateLimitDecision;
use iikiti\CMS\Security\Firewall\RateLimit\FirewallRateLimiterManager;
use iikiti\CMS\Security\Firewall\Visitor\FirewallVisitorTracker;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Debug\TraceableFirewallListener;
use Symfony\Bundle\SecurityBundle\EventListener\FirewallListener;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Stage-1 follow-ups that need more context than the request event: post-authentication rate
 * limits, rate-limit response headers, the 4xx error-storm signal, and concurrency slot release.
 */
final readonly class FirewallFeedbackSubscriber
{
	public function __construct(
		private Security $security,
		private FirewallRateLimiterManager $rateLimiter,
		private FirewallAnomalyDetector $anomalies,
		private FirewallAutoBanManager $autoBans,
		private LoggerInterface $logger,
		#[Autowire('%firewall_enabled%')]
		private readonly bool $enabled = true,
		private ?FirewallVisitorTracker $visitorTracker = null,
	) {
	}

	#[AsEventListener(
		event: KernelEvents::REQUEST,
		after: [FirewallRequestSubscriber::class, FirewallListener::class, TraceableFirewallListener::class],
		before: [McpRuntimeGuardSubscriber::class, BatchCacheDisablerSubscriber::class],
	)]
	public function onPostAuthRequest(RequestEvent $event): void
	{
		if (!$this->enabled || !$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$context = $request->attributes->get(FirewallRequestSubscriber::CONTEXT_ATTRIBUTE);
		if (!is_array($context) || !is_array($context['policy'] ?? null) || !is_array($context['policy']['rateLimits'] ?? null)) {
			return;
		}

		$rateLimits = array_values(array_filter($context['policy']['rateLimits'], 'is_array'));
		if (!$this->hasPostAuthRule($rateLimits)) {
			return;
		}

		try {
			$user = $this->security->getUser();
		} catch (\LogicException) {
			// Stateful lazy firewalls without a SiteRegistry site cannot hydrate User::getRoles().
			return;
		}
		if (null === $user) {
			return;
		}

		$rawToken = trim($request->headers->get('X-AUTH-TOKEN', ''));
		$rateContext = new FirewallRateLimitContext(
			clientIp: (string) $context['clientIp'],
			method: $request->getMethod(),
			path: $request->getPathInfo(),
			routeGroup: (string) ($context['routeGroup'] ?? 'public'),
			authenticated: true,
			userIdentifier: $user->getUserIdentifier(),
			tokenIdentifier: '' !== $rawToken ? hash('sha256', $rawToken) : null,
			siteId: is_int($context['siteId'] ?? null) || is_string($context['siteId'] ?? null) ? $context['siteId'] : null,
		);
		$decisions = $this->rateLimiter->evaluate($rateLimits, 'post_auth', $rateContext);
		$rejected = $this->firstThrottled($decisions);
		if (null === $rejected) {
			return;
		}

		$visitor = $request->attributes->get(FirewallRequestSubscriber::VISITOR_ATTRIBUTE);
		if (is_array($visitor)) {
			$visitor['action'] = 'throttle';
			$request->attributes->set(FirewallRequestSubscriber::VISITOR_ATTRIBUTE, $visitor);
		}

		$response = new JsonResponse(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		foreach ($rejected->toHeaders() as $name => $value) {
			$response->headers->set($name, $value);
		}
		$event->setResponse($response);
	}

	#[AsEventListener(event: KernelEvents::RESPONSE)]
	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$this->enabled || !$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$response = $event->getResponse();

		$decision = $request->attributes->get(FirewallRequestSubscriber::RATE_LIMIT_ATTRIBUTE);
		if ($decision instanceof FirewallRateLimitDecision) {
			foreach ($decision->toHeaders() as $name => $value) {
				if (!$response->headers->has($name)) {
					$response->headers->set($name, $value);
				}
			}
		}

		$context = $request->attributes->get(FirewallRequestSubscriber::CONTEXT_ATTRIBUTE);
		if (!is_array($context) || !is_array($context['policy'] ?? null) || !is_array($context['policy']['dos'] ?? null)) {
			return;
		}
		$dos = $context['policy']['dos'];
		$clientIp = (string) $context['clientIp'];
		$siteId = is_int($context['siteId'] ?? null) || is_string($context['siteId'] ?? null) ? $context['siteId'] : null;

		$stormed = $this->anomalies->recordResponseStatus($clientIp, $response->getStatusCode(), $dos, $siteId);
		if (!$stormed) {
			return;
		}
		$this->logger->info('Firewall 4xx error storm detected.', ['status' => $response->getStatusCode(), 'site_id' => $siteId]);
		if ('enforce' === ($dos['errorStormAction'] ?? 'report')) {
			$this->autoBans->recordStrike($clientIp, 'core:error_storm', 'Client produced a burst of client errors.', $dos, $siteId);
		}
	}

	#[AsEventListener(event: KernelEvents::TERMINATE)]
	public function onKernelTerminate(TerminateEvent $event): void
	{
		if (!$this->enabled) {
			return;
		}
		$request = $event->getRequest();

		$slotKey = $request->attributes->get(FirewallRequestSubscriber::CONCURRENCY_SLOT_ATTRIBUTE);
		if (is_string($slotKey) && '' !== $slotKey) {
			$this->anomalies->releaseConcurrencySlot($slotKey);
		}

		$visitor = $request->attributes->get(FirewallRequestSubscriber::VISITOR_ATTRIBUTE);
		if (null !== $this->visitorTracker && is_array($visitor) && is_string($visitor['clientIp'] ?? null) && '' !== $visitor['clientIp']) {
			try {
				/** @var list<string> $ipChain */
				$ipChain = is_array($visitor['ipChain'] ?? null) ? array_values(array_filter($visitor['ipChain'], 'is_string')) : [];
				$this->visitorTracker->recordAndScheduleResolution(
					clientIp: $visitor['clientIp'],
					ipChain: $ipChain,
					siteId: is_int($visitor['siteId'] ?? null) ? $visitor['siteId'] : 0,
					method: is_string($visitor['method'] ?? null) ? $visitor['method'] : $request->getMethod(),
					path: is_string($visitor['path'] ?? null) ? $visitor['path'] : $request->getPathInfo(),
					action: is_string($visitor['action'] ?? null) ? $visitor['action'] : 'allow',
				);
			} catch (\Throwable $exception) {
				$this->logger->warning('Firewall visitor post-response tracking failed.', ['exception' => $exception]);
			}
		}
	}

	/** @param list<array<string,mixed>> $rules */
	private function hasPostAuthRule(array $rules): bool
	{
		foreach ($rules as $rule) {
			if (true === ($rule['enabled'] ?? true) && in_array($rule['keyBy'] ?? '', ['user', 'token'], true)) {
				return true;
			}
		}

		return false;
	}

	/** @param list<FirewallRateLimitDecision> $decisions */
	private function firstThrottled(array $decisions): ?FirewallRateLimitDecision
	{
		foreach ($decisions as $decision) {
			if (!$decision->accepted && 'throttle' === $decision->action) {
				return $decision;
			}
		}

		return null;
	}
}
