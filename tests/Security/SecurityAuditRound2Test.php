<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use iikiti\CMS\Cache\Edge\PurgeContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Enum\EnumCase;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\Firewall\FirewallAdminScopeGuard;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\CdnFastly\Purger\FastlyCdnPurger;
use iikiti\Extension\MfaTotp\Strategy\TotpTokenStrategy;
use OTPHP\TOTP;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SecurityAuditRound2Test extends TestCase
{
	public function testFirewallAdminScopeGuardRejectsSiteAdminOnGlobalRoute(): void
	{
		$user = self::createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([]);
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$policy = new SiteAccessPolicy(
			self::createStub(SiteRepository::class),
			new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]),
		);

		$guard = new FirewallAdminScopeGuard($security, $policy);

		$this->expectException(AccessDeniedHttpException::class);
		$guard->assertScopeAccess([]);
	}

	public function testFirewallAdminScopeGuardAllowsGlobalAdmin(): void
	{
		$user = self::createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([new EnumCase('SUPER_ADMIN', 'ROLE_SUPER_ADMIN')]);
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$policy = new SiteAccessPolicy(
			self::createStub(SiteRepository::class),
			new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]),
		);

		$guard = new FirewallAdminScopeGuard($security, $policy);
		$guard->assertGlobalAccess();
		$guard->assertScopeAccess([]);
		$this->addToAssertionCount(1);
	}

	public function testFastlyCdnPurgerRejectsNonStandardPortAndCredentials(): void
	{
		$client = new MockHttpClient([new MockResponse('', ['http_code' => 200])]);
		$purger = new FastlyCdnPurger($client);
		$context = new PurgeContext(self::createStub(Site::class), [], static fn (): string => 'fastly-secret');

		$badPort = $purger->purgeUrls($context, ['https://example.com:8443/page']);
		self::assertFalse($badPort->success);

		$badCreds = $purger->purgeUrls($context, ['https://user:pass@example.com/page']);
		self::assertFalse($badCreds->success);

		$good = $purger->purgeUrls($context, ['https://example.com/page']);
		self::assertTrue($good->success);
	}

	public function testTotpTokenStrategyRejectsReplayWithinWindow(): void
	{
		$cache = new ArrayAdapter();
		$strategy = new TotpTokenStrategy($cache);
		$secret = TOTP::generate()->getSecret();
		$challenge = $strategy->generateChallenge($secret);
		$otp = TOTP::createFromSecret($secret);
		$code = $otp->now();

		$firstErrors = $strategy->validateChallenge($challenge, $code);
		self::assertSame([], $firstErrors);
		$replayErrors = $strategy->validateChallenge($challenge, $code);
		self::assertCount(1, $replayErrors);
	}
}
