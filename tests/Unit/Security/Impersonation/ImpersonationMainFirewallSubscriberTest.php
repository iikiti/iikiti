<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security\Impersonation;

use iikiti\CMS\Authentication\Token\AuthenticationToken;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\DynamicRoleHierarchy;
use iikiti\CMS\Security\Impersonation\ImpersonationContext;
use iikiti\CMS\Security\Impersonation\ImpersonationMainFirewallSubscriber;
use iikiti\CMS\Security\Impersonation\ImpersonationManager;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class ImpersonationMainFirewallSubscriberTest extends TestCase
{
	protected function tearDown(): void
	{
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'populated')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'siteStack')->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testRejectsMfaPendingAuthenticationToken(): void
	{
		$actor = $this->makeUser(1, 'superadmin', [0 => ['ROLE_SUPER_ADMIN']]);
		$associated = new PostAuthenticationToken($actor, 'main', $actor->getRoles());
		$mfaProxy = new AuthenticationToken(['ROLE_SUPER_ADMIN']);
		$mfaProxy->setAssociatedToken($associated);

		$tokenStorage = new TokenStorage();
		$tokenStorage->setToken($mfaProxy);

		$session = new Session(new MockArraySessionStorage());
		$session->set(ImpersonationManager::SESSION_KEY, 42);
		$request = Request::create('/private-page', 'GET');
		$request->setSession($session);

		$subscriber = $this->createSubscriber($tokenStorage, $this->makeUser(2, 'editor', [0 => ['ROLE_EDITOR']]));
		$subscriber->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

		self::assertSame($mfaProxy, $tokenStorage->getToken());
		self::assertNull($request->attributes->get(ImpersonationManager::REQUEST_ATTRIBUTE));
		self::assertNull($session->get(ImpersonationManager::SESSION_KEY));
	}

	public function testPreservesSiteScopedRolesAndRestoresOriginalTokenOnMainResponse(): void
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, 7);
		SiteRegistry::pushSite($site);

		$actor = $this->makeUser(1, 'superadmin', [0 => ['ROLE_SUPER_ADMIN']]);
		$target = $this->makeUser(2, 'site7editor', [7 => ['ROLE_EDITOR']]);
		$originalToken = new PostAuthenticationToken($actor, 'main', $actor->getRoles());

		$tokenStorage = new TokenStorage();
		$tokenStorage->setToken($originalToken);

		$session = new Session(new MockArraySessionStorage());
		$session->set(ImpersonationManager::SESSION_KEY, 42);
		$request = Request::create('/intranet', 'GET');
		$request->setSession($session);

		$subscriber = $this->createSubscriber($tokenStorage, $target, mfaAllowed: true);
		$kernel = $this->createStub(HttpKernelInterface::class);
		$subscriber->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

		$swapped = $tokenStorage->getToken();
		self::assertInstanceOf(PostAuthenticationToken::class, $swapped);
		self::assertSame($target, $swapped->getUser());
		self::assertContains('ROLE_EDITOR', $swapped->getRoleNames());
		self::assertSame([], $swapped->getAuthenticationProofs());
		self::assertTrue($request->attributes->get('_iikiti_restricted_response'));

		// Sub-request response MUST NOT restore original token prematurely.
		$subscriber->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST, new Response('fragment')));
		self::assertSame($swapped, $tokenStorage->getToken());

		// Main-request response restores original token before ContextListener saves session.
		$subscriber->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('page')));
		self::assertSame($originalToken, $tokenStorage->getToken());

		$subscriber->onKernelFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
		self::assertSame($originalToken, $tokenStorage->getToken());
	}

	private function createSubscriber(TokenStorage $tokenStorage, User $target, bool $mfaAllowed = false): ImpersonationMainFirewallSubscriber
	{
		$context = new ImpersonationContext(
			sessionId: 42,
			actorUserId: 1,
			actorUsername: 'superadmin',
			targetUserId: 2,
			targetUsername: $target->getUsername() ?? 'target',
			expiresAt: new \DateTimeImmutable('+15 minutes'),
			reason: 'Testing',
		);

		$manager = $this->createStub(ImpersonationManager::class);
		$manager->method('resolveActiveSession')->willReturn($context);

		$userRepo = $this->createStub(UserRepository::class);
		$userRepo->method('find')->willReturn($target);

		$security = $this->createStub(Security::class);
		$security->method('isGranted')->willReturn($mfaAllowed);
		$mfaGate = new MfaAuthenticationGate($security, $tokenStorage);

		$siteRepo = $this->createStub(SiteRepository::class);
		$siteRepo->method('findAll')->willReturn([]);
		$roleHierarchy = new RoleHierarchy(new DynamicRoleHierarchy()->getMergedHierarchy());
		$siteAccessPolicy = new SiteAccessPolicy($siteRepo, $roleHierarchy);

		return new ImpersonationMainFirewallSubscriber($tokenStorage, $manager, $userRepo, $mfaGate, $siteAccessPolicy);
	}

	/**
	 * @param array<int, list<string>> $roles
	 */
	private function makeUser(int $id, string $username, array $roles): User
	{
		$user = new User();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($user, $id);
		$user->setProperty('username', $username);
		$user->setProperty('roles', $roles);
		$user->setAccountStatus(User::ACCOUNT_STATUS_ACTIVE);

		return $user;
	}
}
