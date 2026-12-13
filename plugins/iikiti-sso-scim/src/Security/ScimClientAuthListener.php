<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Security;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\Firewall\FirewallRequestSubscriber;
use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Http\ScimErrorResponse;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use iikiti\Extension\SsoScim\SsoScimBundle;
use Symfony\Bundle\SecurityBundle\Debug\TraceableFirewallListener;
use Symfony\Bundle\SecurityBundle\EventListener\FirewallListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Authenticates SCIM 2.0 Bearer tokens on `/api/scim/v2` and `/api/scim/v2/*`.
 *
 * Ordered after FirewallRequestSubscriber (priority 200+) and before Symfony's
 * FirewallListener (priority 8) so IP bans/DoS/WAF run first and stray
 * X-AUTH-TOKEN headers never reach ApiTokenAuthenticator.
 */
final class ScimClientAuthListener
{
	private const string PUSHED_SITE_ATTR = '_iikiti_scim_pushed_site';

	public function __construct(
		private readonly ScimClientRepository $clients,
		private readonly ScimTokenGenerator $tokenGenerator,
		private readonly ScimRateLimiter $rateLimiter,
		private readonly PluginActivationChecker $activationChecker,
		private readonly SiteRepository $sites,
		private readonly EntityManagerInterface $entityManager,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?ProfilerTimer $timer = null,
	) {
	}

	#[AsEventListener(
		event: KernelEvents::REQUEST,
		after: [FirewallRequestSubscriber::class],
		before: [FirewallListener::class, TraceableFirewallListener::class],
	)]
	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$path = $request->getPathInfo();
		if ('/api/scim/v2' !== $path && !str_starts_with($path, '/api/scim/v2/')) {
			return;
		}

		$run = function () use ($event, $request): void {
			$this->authenticate($event, $request);
		};

		if (null !== $this->timer) {
			$this->timer->measure('iikiti.scim.auth', $run, 'security');
		} else {
			$run();
		}
	}

	#[AsEventListener(event: KernelEvents::FINISH_REQUEST, priority: 0)]
	public function onFinishRequest(FinishRequestEvent $event): void
	{
		$request = $event->getRequest();
		if (true === $request->attributes->get(self::PUSHED_SITE_ATTR)) {
			SiteRegistry::popSite();
			$request->attributes->remove(self::PUSHED_SITE_ATTR);
		}
	}

	private function authenticate(RequestEvent $event, Request $request): void
	{
		$ip = $request->getClientIp() ?? 'unknown';

		$failLimit = $this->rateLimiter->checkAuthFailureLimit($ip);
		if (!$failLimit['allowed']) {
			$event->setResponse(ScimErrorResponse::create(
				Response::HTTP_TOO_MANY_REQUESTS,
				'Too many failed authentication attempts.',
				headers: ['Retry-After' => (string) $failLimit['retryAfter']],
			));

			return;
		}

		if ($request->headers->has('X-AUTH-TOKEN')) {
			$this->failAuth($event, $ip, 'x_auth_token_not_allowed');

			return;
		}

		$authHeader = $request->headers->get('Authorization');
		if (!\is_string($authHeader) || !str_starts_with($authHeader, 'Bearer ')) {
			$this->failAuth($event, $ip, 'missing_bearer');

			return;
		}

		$token = trim(substr($authHeader, 7));
		if (!str_starts_with($token, ScimClient::TOKEN_PREFIX) || strlen($token) < 20) {
			$this->failAuth($event, $ip, 'invalid_token_format');

			return;
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$hash = $this->tokenGenerator->hash($token);
		$client = $this->clients->findByActiveTokenHash($hash, $now);

		if (!$client instanceof ScimClient || !$client->isEnabled()) {
			$this->failAuth($event, $ip, 'unknown_or_disabled_client');

			return;
		}

		$clientId = (int) $client->getId();
		$siteId = $client->getSiteId();

		// Site context pinning (R2) + plugin activation check.
		if ($siteId > 0) {
			if (SiteRegistry::hasCurrent()) {
				$currentSite = SiteRegistry::getCurrent();
				if ((int) $currentSite->getId() !== $siteId) {
					$event->setResponse(ScimErrorResponse::create(
						Response::HTTP_FORBIDDEN,
						'SCIM client token is not valid for this site host.',
					));

					return;
				}
			} else {
				$site = $this->sites->find($siteId);
				if (!$site instanceof Site) {
					$event->setResponse(ScimErrorResponse::create(
						Response::HTTP_UNAUTHORIZED,
						'SCIM client site no longer exists.',
					));

					return;
				}
				SiteRegistry::pushSite($site);
				$request->attributes->set(self::PUSHED_SITE_ATTR, true);
			}

			if (!$this->activationChecker->isActive(SsoScimBundle::PLUGIN_SLUG, 'site')) {
				$event->setResponse(ScimErrorResponse::create(
					Response::HTTP_UNAUTHORIZED,
					'SCIM provisioning is not active for this site.',
				));

				return;
			}
		} else {
			if (!$this->activationChecker->isActive(SsoScimBundle::PLUGIN_SLUG, 'application')) {
				$event->setResponse(ScimErrorResponse::create(
					Response::HTTP_UNAUTHORIZED,
					'SCIM provisioning is not active.',
				));

				return;
			}
		}

		$budget = $this->rateLimiter->consumeClientBudget($clientId, 1);
		if (!$budget['allowed']) {
			$event->setResponse(ScimErrorResponse::create(
				Response::HTTP_TOO_MANY_REQUESTS,
				'SCIM client rate limit exceeded.',
				headers: ['Retry-After' => (string) $budget['retryAfter']],
			));

			return;
		}

		// Throttle token_last_used_at updates to at most once per minute via direct DBAL UPDATE (no ORM flush in REQUEST).
		$lastUsed = $client->getTokenLastUsedAt();
		if (null === $lastUsed || ($now->getTimestamp() - $lastUsed->getTimestamp()) >= 60) {
			$client->setTokenLastUsedAt($now);
			if (null !== $this->tableNames) {
				$table = $this->tableNames->resolve('scim_clients');
				$this->entityManager->getConnection()->executeStatement(
					sprintf('UPDATE %s SET token_last_used_at = :now WHERE id = :id', $table),
					['now' => $now->format(\DateTimeInterface::ATOM), 'id' => $clientId],
				);
			}
		}

		$request->attributes->set(
			ScimClientContext::REQUEST_ATTRIBUTE,
			new ScimClientContext($client, $clientId, $siteId),
		);
	}

	private function failAuth(RequestEvent $event, string $ip, string $reason): void
	{
		$this->rateLimiter->recordAuthFailure($ip);

		if ($this->rateLimiter->shouldAuditAuthFailure($ip)) {
			$this->auditRecorder?->record(
				summary: sprintf('SCIM authentication failed (%s)', $reason),
				action: 'scim_auth_failed',
				objectType: 'ScimClient',
				details: ['reason' => $reason, 'ip' => $ip],
				actorType: 'system',
			);
		}

		$event->setResponse(ScimErrorResponse::create(
			Response::HTTP_UNAUTHORIZED,
			'Invalid or missing SCIM Bearer token.',
			headers: ['WWW-Authenticate' => 'Bearer realm="iikiti-scim"'],
		));
	}
}
