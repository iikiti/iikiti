<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security\Firewall;

use iikiti\CMS\Security\Firewall\Event\FirewallHostnameResolvedEvent;
use iikiti\CMS\Security\Firewall\Event\FirewallVisitorSeenEvent;
use iikiti\CMS\Security\Firewall\FirewallAction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class FirewallVisitorEventsTest extends TestCase
{
	public function testVisitorSeenEventSeverityIsMonotonic(): void
	{
		$event = new FirewallVisitorSeenEvent(
			clientIp: '93.184.216.34',
			ipChain: ['93.184.216.34'],
			siteId: 1,
			method: 'GET',
			path: '/login',
			routeGroup: 'auth',
			cachedHostname: 'host.example.com',
			cachedHostnameVerified: true,
		);

		self::assertFalse($event->isDenied());
		self::assertFalse($event->isChallengeRequested());

		$event->challenge('plugin:challenge', 'Suspicious visitor');
		self::assertTrue($event->isChallengeRequested());
		self::assertFalse($event->isDenied());

		// Deny overrides challenge and cannot be downgraded.
		$event->deny('plugin:deny', 'Blocked visitor', Response::HTTP_FORBIDDEN, true, 2);
		$event->challenge('plugin:challenge-2', 'Another challenge');

		self::assertTrue($event->isDenied());
		self::assertFalse($event->isChallengeRequested());
		self::assertSame(FirewallAction::Deny, $event->getAction());
		self::assertSame(Response::HTTP_FORBIDDEN, $event->getStatusCode());
		self::assertCount(3, $event->getFindings());
		self::assertCount(1, $event->getStrikes());
		self::assertSame(2, $event->getStrikes()[0]['weight']);
	}

	public function testHostnameResolvedEventRecordsBanAndStrikeRequests(): void
	{
		$event = new FirewallHostnameResolvedEvent(
			clientIp: '93.184.216.34',
			siteId: 2,
			hostname: 'bad-scraper.example.net',
			forwardConfirmed: true,
			status: 'resolved',
			resolvedAt: new \DateTimeImmutable('2026-12-17T10:00:00Z'),
		);

		$event->requestBan('plugin:bad-host', 'Blocked hostname pattern', 7200, 0);
		$event->requestStrike('plugin:host-strike', 'Suspicious PTR', 3);

		self::assertCount(1, $event->getBanRequests());
		self::assertSame(7200, $event->getBanRequests()[0]['ttlSeconds']);
		self::assertSame(0, $event->getBanRequests()[0]['siteId']);
		self::assertCount(1, $event->getStrikeRequests());
		self::assertSame(3, $event->getStrikeRequests()[0]['weight']);
	}

	public function testDenyClampsInvalidStatusCodesToForbidden(): void
	{
		$event = new FirewallVisitorSeenEvent('93.184.216.34', ['93.184.216.34'], 0, 'GET', '/', 'public');
		$event->deny('test:bad-status', 'Invalid code', 200, false);

		self::assertSame(Response::HTTP_FORBIDDEN, $event->getStatusCode());
	}
}
