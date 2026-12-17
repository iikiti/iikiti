<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\FirewallIpBan;
use iikiti\CMS\Entity\FirewallVisitor;
use iikiti\CMS\Message\ResolveFirewallVisitorHostnameMessage;
use iikiti\CMS\MessageHandler\ResolveFirewallVisitorHostnameHandler;
use iikiti\CMS\Repository\FirewallIpBanRepository;
use iikiti\CMS\Repository\FirewallVisitorRepository;
use iikiti\CMS\Repository\Object\FirewallIpRuleRepository;
use iikiti\CMS\Security\Firewall\Bot\DnsLookupInterface;
use iikiti\CMS\Security\Firewall\Dos\FirewallAutoBanManager;
use iikiti\CMS\Security\Firewall\Event\FirewallHostnameResolvedEvent;
use iikiti\CMS\Security\Firewall\Ip\FirewallIpRuleStore;
use iikiti\CMS\Security\Firewall\Policy\FirewallProtectionPolicyResolverInterface;
use iikiti\CMS\Security\Firewall\Policy\FirewallResolvedPolicy;
use iikiti\CMS\Security\Firewall\Visitor\FirewallVisitorTracker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\MessageBusInterface;

final class ResolveFirewallVisitorHostnameHandlerTest extends TestCase
{
	public function testResolvesHostnameUpdatesCacheAndAppliesListenerActions(): void
	{
		$dns = new class implements DnsLookupInterface {
			public function reverseLookup(string $ip): ?string
			{
				return 'crawler.example.com';
			}

			public function forwardLookup(string $hostname): array
			{
				return ['93.184.216.34'];
			}
		};

		$repo = $this->createMock(FirewallVisitorRepository::class);
		$repo->expects(self::once())->
			method('updateHostnameResolution')->
			with(
				'93.184.216.34',
				'crawler.example.com',
				true,
				FirewallVisitor::STATUS_RESOLVED,
				self::isInstanceOf(\DateTimeImmutable::class),
			)->
			willReturn(1);

		$cache = new ArrayAdapter();
		$tracker = new FirewallVisitorTracker($repo, $this->createStub(MessageBusInterface::class), $cache, new NullLogger());

		$dispatcher = new EventDispatcher();
		$seenEvent = null;
		$dispatcher->addListener(FirewallHostnameResolvedEvent::NAME, static function (FirewallHostnameResolvedEvent $event) use (&$seenEvent): void {
			$seenEvent = $event;
			$event->requestBan('test:bad-ptr', 'Blocked bad PTR', 1800, 0);
			$event->requestStrike('test:ptr-strike', 'Strike bad PTR', 2);
		});

		$banRepo = $this->createStub(FirewallIpBanRepository::class);
		$banRepo->method('findActiveOneByCidr')->willReturn(null);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::once())->method('persist')->with(self::isInstanceOf(FirewallIpBan::class));
		$em->expects(self::once())->method('flush');

		$ruleStore = new FirewallIpRuleStore(
			$this->createStub(FirewallIpRuleRepository::class),
			new ArrayAdapter(),
			new NullLogger(),
		);
		$autoBans = new FirewallAutoBanManager($banRepo, $em, $ruleStore, $cache, new NullLogger());

		$policyResolver = $this->createStub(FirewallProtectionPolicyResolverInterface::class);
		$policyResolver->method('resolveFor')->willReturn(new FirewallResolvedPolicy(
			rateLimits: [],
			dos: ['autoBanEnabled' => true, 'autoBanStrikeThreshold' => 5],
			bots: [],
		));

		$handler = new ResolveFirewallVisitorHostnameHandler(
			dns: $dns,
			visitors: $repo,
			tracker: $tracker,
			eventDispatcher: $dispatcher,
			autoBans: $autoBans,
			policyResolver: $policyResolver,
			entityManager: $em,
			logger: new NullLogger(),
		);

		$handler(new ResolveFirewallVisitorHostnameMessage('93.184.216.34', 0));

		self::assertInstanceOf(FirewallHostnameResolvedEvent::class, $seenEvent);
		self::assertSame('crawler.example.com', $seenEvent->hostname);
		self::assertTrue($seenEvent->forwardConfirmed);
		self::assertSame(FirewallVisitor::STATUS_RESOLVED, $seenEvent->status);

		$cached = $tracker->getCachedHostname('93.184.216.34');
		self::assertNotNull($cached);
		self::assertSame('crawler.example.com', $cached['hostname']);
		self::assertTrue($cached['verified']);
	}
}
