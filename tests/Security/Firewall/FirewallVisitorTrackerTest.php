<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security\Firewall;

use iikiti\CMS\Entity\FirewallVisitor;
use iikiti\CMS\Message\ResolveFirewallVisitorHostnameMessage;
use iikiti\CMS\Repository\FirewallVisitorRepository;
use iikiti\CMS\Security\Firewall\Visitor\FirewallVisitorTracker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class FirewallVisitorTrackerTest extends TestCase
{
	public function testRecordsVisitAndDispatchesDnsOncePerIp(): void
	{
		$repo = $this->createMock(FirewallVisitorRepository::class);
		$repo->expects(self::once())->
			method('recordVisit')->
			with(
				siteId: 4,
				ipAddress: '93.184.216.34',
				ipChain: null,
				method: 'GET',
				path: '/articles',
				action: 'allow',
				hitDelta: 1,
				initialHostnameStatus: FirewallVisitor::STATUS_PENDING,
			);

		$dispatched = [];
		$bus = new class($dispatched) implements MessageBusInterface {
			/** @param list<object> $dispatched */
			public function __construct(public array &$dispatched)
			{
			}

			public function dispatch(object $message, array $stamps = []): Envelope
			{
				$this->dispatched[] = $message;

				return new Envelope($message, $stamps);
			}
		};

		$cache = new ArrayAdapter();
		$tracker = new FirewallVisitorTracker($repo, $bus, $cache, new NullLogger(), 'api');

		$tracker->recordAndScheduleResolution('93.184.216.34', ['93.184.216.34'], 4, 'GET', '/articles', 'allow');
		// Second call within 30s coalescing window + 5m DNS dedupe window: no second DB write or DNS dispatch.
		$tracker->recordAndScheduleResolution('93.184.216.34', ['93.184.216.34'], 4, 'GET', '/articles', 'allow');

		self::assertCount(1, $dispatched);
		self::assertInstanceOf(ResolveFirewallVisitorHostnameMessage::class, $dispatched[0]);
		self::assertSame('93.184.216.34', $dispatched[0]->ipAddress);
		self::assertSame(4, $dispatched[0]->siteId);
	}

	public function testSkipsDnsForPrivateIpsAndSkipsPersistenceOnConsumer(): void
	{
		$repo = $this->createMock(FirewallVisitorRepository::class);
		$repo->expects(self::once())->
			method('recordVisit')->
			with(
				siteId: 0,
				ipAddress: '127.0.0.1',
				ipChain: null,
				method: 'GET',
				path: '/',
				action: 'allow',
				hitDelta: 1,
				initialHostnameStatus: FirewallVisitor::STATUS_UNRESOLVED,
			);

		$bus = $this->createMock(MessageBusInterface::class);
		$bus->expects(self::never())->method('dispatch');

		$cache = new ArrayAdapter();
		$tracker = new FirewallVisitorTracker($repo, $bus, $cache, new NullLogger(), 'api');
		$tracker->recordAndScheduleResolution('127.0.0.1', ['127.0.0.1'], 0, 'GET', '/', 'allow');

		$consumerRepo = $this->createMock(FirewallVisitorRepository::class);
		$consumerRepo->expects(self::never())->method('recordVisit');
		$consumerTracker = new FirewallVisitorTracker($consumerRepo, $bus, $cache, new NullLogger(), 'consumer');
		$consumerTracker->recordAndScheduleResolution('93.184.216.34', ['93.184.216.34'], 0, 'GET', '/', 'allow');
	}

	public function testExtractIpChainCapsAndNormalizes(): void
	{
		$repo = $this->createStub(FirewallVisitorRepository::class);
		$bus = $this->createStub(MessageBusInterface::class);
		$tracker = new FirewallVisitorTracker($repo, $bus, new ArrayAdapter(), new NullLogger());

		$request = Request::create('/test', 'GET', [], [], [], ['REMOTE_ADDR' => '93.184.216.34']);
		$info = $tracker->extractIpChain($request);

		self::assertSame('93.184.216.34', $info['clientIp']);
		self::assertSame(['93.184.216.34'], $info['ipChain']);
	}

	public function testSkipsDnsForBlockedIpsAndEnforcesSubnetBudget(): void
	{
		$repo = $this->createStub(FirewallVisitorRepository::class);
		$dispatched = [];
		$bus = new class($dispatched) implements MessageBusInterface {
			/** @param list<object> $dispatched */
			public function __construct(public array &$dispatched)
			{
			}

			public function dispatch(object $message, array $stamps = []): Envelope
			{
				$this->dispatched[] = $message;

				return new Envelope($message, $stamps);
			}
		};

		$tracker = new FirewallVisitorTracker($repo, $bus, new ArrayAdapter(), new NullLogger(), 'api');

		// Blocked IPs must never enqueue DNS lookups.
		$tracker->recordAndScheduleResolution('93.184.216.1', ['93.184.216.1'], 0, 'GET', '/', 'ip_block');
		self::assertCount(0, $dispatched);

		// Per-subnet /24 budget caps at 5 DNS dispatches per minute.
		for ($i = 10; $i < 20; ++$i) {
			$ip = sprintf('93.184.216.%d', $i);
			$tracker->recordAndScheduleResolution($ip, [$ip], 0, 'GET', '/', 'allow');
		}
		self::assertCount(5, $dispatched);
	}
}
