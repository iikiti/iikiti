<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security;

use iikiti\CMS\Entity\Security\ApiConnection;
use iikiti\CMS\Security\ApiConnection\AbilityMatcher;
use iikiti\CMS\Security\ApiConnection\AbilityRegistry;
use iikiti\CMS\Security\ApiConnection\ApiConnectionContext;
use iikiti\CMS\Security\ApiConnection\RouteAbilityResolver;
use iikiti\CMS\Security\SudoModeGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ApiConnectionAbilityTest extends TestCase
{
	public function testReadOnlyMcpConnectionAllowsReadsAndDeniesWrites(): void
	{
		$matcher = new AbilityMatcher();
		$connection = $this->makeConnection(abilities: ['*:read'], channel: ApiConnection::CHANNEL_MCP);

		self::assertTrue($matcher->matches($connection, 'sites:read'));
		self::assertTrue($matcher->matches($connection, 'logs:audit:read'));
		self::assertFalse($matcher->matches($connection, 'sites:write'));
		self::assertFalse($matcher->matches($connection, 'content:write'));
		self::assertTrue($connection->isChannelAllowed(true));
		self::assertFalse($connection->isChannelAllowed(false));
	}

	public function testDenyOverridesAllow(): void
	{
		$matcher = new AbilityMatcher();
		$connection = $this->makeConnection(
			abilities: ['*:read', 'content:write'],
			deniedAbilities: ['logs:system:read'],
		);

		self::assertTrue($matcher->matches($connection, 'content:write'));
		self::assertTrue($matcher->matches($connection, 'logs:audit:read'));
		self::assertFalse($matcher->matches($connection, 'logs:system:read'));
	}

	public function testSiteAndIpRestrictionsAndRevocation(): void
	{
		$connection = $this->makeConnection(
			abilities: ['sites:read'],
			siteScope: ApiConnection::SITE_SCOPE_SPECIFIC,
			allowedSiteIds: [2, 5],
			ipAllowlist: ['192.0.2.0/24'],
		);

		self::assertTrue($connection->isSiteAllowed(2));
		self::assertFalse($connection->isSiteAllowed(3));
		self::assertTrue($connection->isIpAllowed('192.0.2.44'));
		self::assertFalse($connection->isIpAllowed('198.51.100.10'));
		self::assertTrue($connection->isActive());

		$connection->revoke();
		self::assertFalse($connection->isActive());
	}

	public function testRouteAbilityResolverMapsEndpointsAndFailsClosed(): void
	{
		$resolver = new RouteAbilityResolver();

		self::assertSame('sites:read', $resolver->resolveForEndpoint('GET', '/api/admin/sites'));
		self::assertSame('sites:write', $resolver->resolveForEndpoint('POST', '/api/admin/sites'));
		self::assertSame('sites:status', $resolver->resolveForEndpoint('PUT', '/api/admin/sites/1/status'));
		self::assertSame('sites:database', $resolver->resolveForEndpoint('POST', '/api/admin/sites/1/database/test'));
		self::assertSame('sites:delete', $resolver->resolveForEndpoint('DELETE', '/api/admin/sites/1'));
		self::assertSame('users:site_assign', $resolver->resolveForEndpoint('PUT', '/api/admin/users/4/sites/2'));
		self::assertSame('mail:relays:write', $resolver->resolveForEndpoint('POST', '/api/admin/plugins/iikiti-communications/transports'));
		self::assertSame('mail:resend', $resolver->resolveForEndpoint('POST', '/api/admin/plugins/iikiti-communications/deliveries/9/resend'));
		self::assertSame('logs:audit:read', $resolver->resolveForEndpoint('GET', '/api/admin/audit-logs'));
		self::assertSame('logs:system:read', $resolver->resolveForEndpoint('GET', '/api/admin/logs/app'));
		self::assertSame('pipelines:write', $resolver->resolveForEndpoint('POST', '/api/admin/pipelines'));
		self::assertNull($resolver->resolveForEndpoint('POST', '/api/unmapped/custom/thing'));
	}

	public function testAbilityRegistryExtractsSudoAbilities(): void
	{
		$registry = new AbilityRegistry();
		$sudo = $registry->extractSudoAbilities(['sites:read', 'sites:write', 'mail:relays:write']);

		self::assertContains('sites:write', $sudo);
		self::assertContains('mail:relays:write', $sudo);
		self::assertNotContains('sites:read', $sudo);
	}

	public function testSudoModeGuardBridgesGrantedSudoAbilityAndFailsClosedOtherwise(): void
	{
		$connection = $this->makeConnection(
			abilities: ['sites:write'],
			grantedSudoAbilities: ['sites:write'],
		);

		$request = Request::create('/api/admin/sites', 'POST');
		$request->attributes->set(ApiConnectionContext::REQUEST_ATTRIBUTE, new ApiConnectionContext($connection));
		$stack = new RequestStack();
		$stack->push($request);

		$security = self::createStub(Security::class);
		$guard = new SudoModeGuard($security, null, $stack, new AbilityMatcher());

		// Granted sudo ability passes.
		$guard->requireRecentAuthentication('sites:write');

		// Ungranted ability fails closed.
		try {
			$guard->requireRecentAuthentication('sites:delete');
			self::fail('Expected sites:delete to be denied.');
		} catch (AccessDeniedException) {
			$this->addToAssertionCount(1);
		}

		// Null ability (unaudited callsite) always fails closed for API connections.
		$this->expectException(AccessDeniedException::class);
		$guard->requireRecentAuthentication(null);
	}

	/**
	 * @param list<string> $abilities
	 * @param list<string> $deniedAbilities
	 * @param list<string> $grantedSudoAbilities
	 * @param list<int>    $allowedSiteIds
	 * @param list<string> $ipAllowlist
	 */
	private function makeConnection(
		array $abilities,
		array $deniedAbilities = [],
		array $grantedSudoAbilities = [],
		string $channel = ApiConnection::CHANNEL_BOTH,
		string $siteScope = ApiConnection::SITE_SCOPE_ALL,
		array $allowedSiteIds = [],
		array $ipAllowlist = [],
	): ApiConnection {
		return new ApiConnection(
			uuid: '11111111-1111-4111-8111-111111111111',
			name: 'Test Connection',
			ownerUserId: 1,
			createdByUserId: 1,
			channel: $channel,
			tokenPrefix: 'iik_mcp_12345678',
			tokenHash: hash('sha256', 'secret'),
			abilities: $abilities,
			deniedAbilities: $deniedAbilities,
			grantedSudoAbilities: $grantedSudoAbilities,
			siteScope: $siteScope,
			allowedSiteIds: $allowedSiteIds,
			ipAllowlist: $ipAllowlist,
		);
	}
}
