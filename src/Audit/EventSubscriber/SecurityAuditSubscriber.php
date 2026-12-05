<?php

declare(strict_types=1);

namespace iikiti\CMS\Audit\EventSubscriber;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Records interactive login and logout as top-level audit events.
 *
 * Each opens its own named event, so any ApiToken creation that happens during
 * login is attached to it as a sub-event rather than appearing as a stray row.
 * The request-level listener sees these events already open and leaves them be.
 */
class SecurityAuditSubscriber implements EventSubscriberInterface
{
	private const LOGIN_FAILURE_DEDUPE_SECONDS = 60;
	private const LOGIN_FAILURE_DEDUPE_PREFIX = 'audit_login_fail_v1_';

	public function __construct(
		private readonly AuditRecorder $recorder,
		private readonly RequestStack $requestStack,
		#[Autowire(service: 'cache.firewall_ratelimit')]
		private readonly ?CacheItemPoolInterface $dedupeCache = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			LoginSuccessEvent::class => ['onLoginSuccess', 0],
			LoginFailureEvent::class => ['onLoginFailure', 0],
			LogoutEvent::class => ['onLogout', 0],
		];
	}

	public function onLoginSuccess(LoginSuccessEvent $event): void
	{
		// Only the interactive form login is audited; API token auth is stateless.
		if ('main' !== $event->getFirewallName()) {
			return;
		}

		$user = $event->getUser();
		if (!$user instanceof User) {
			return;
		}

		$ip = $this->requestStack->getCurrentRequest()?->getClientIp();
		$summary = sprintf('%s logged in%s', $user->getUserIdentifier(), null !== $ip ? sprintf(' from %s', $ip) : '');

		$this->recorder->openEvent('logged_in', $summary, ['userId' => $user->getId()]);
		$this->recorder->closeEvent();
	}

	public function onLoginFailure(LoginFailureEvent $event): void
	{
		if ('main' !== $event->getFirewallName()) {
			return;
		}

		$ip = $this->requestStack->getCurrentRequest()?->getClientIp() ?? 'unknown';
		$identifier = '';
		$passport = $event->getPassport();
		if (null !== $passport && $passport->hasBadge(\Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge::class)) {
			/** @var \Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge $badge */
			$badge = $passport->getBadge(\Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge::class);
			$identifier = $badge->getUserIdentifier();
		}

		if (!$this->claimLoginFailureDedupeSlot($ip, $identifier)) {
			return;
		}

		$label = '' !== $identifier ? $identifier : 'unknown user';
		$summary = sprintf('Failed login attempt for %s from %s', $label, $ip);

		$this->recorder->record(
			summary: $summary,
			action: 'login_failed',
			objectType: 'User',
			details: [
				'identifier' => $identifier,
				'ipAddress' => $ip,
				'reason' => $event->getException()->getMessageKey(),
			],
		);
	}

	private function claimLoginFailureDedupeSlot(string $ip, string $identifier): bool
	{
		if (null === $this->dedupeCache) {
			return true;
		}

		$key = self::LOGIN_FAILURE_DEDUPE_PREFIX.hash('sha256', $ip."\0".strtolower($identifier));
		try {
			$item = $this->dedupeCache->getItem($key);
			if ($item->isHit()) {
				return false;
			}
			$item->set(true);
			$item->expiresAfter(self::LOGIN_FAILURE_DEDUPE_SECONDS);
			$this->dedupeCache->save($item);

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	public function onLogout(LogoutEvent $event): void
	{
		$user = $event->getToken()?->getUser();
		$username = $user instanceof User ? $user->getUserIdentifier() : 'Unknown user';

		$summary = sprintf('%s logged out', $username);

		$this->recorder->openEvent('logged_out', $summary, ['userId' => $user instanceof User ? $user->getId() : null]);
		$this->recorder->closeEvent();
	}
}
