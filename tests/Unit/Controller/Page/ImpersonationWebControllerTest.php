<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Controller\Page;

use iikiti\CMS\Api\ApiSessionTokenProvider;
use iikiti\CMS\Api\BusinessApiClient;
use iikiti\CMS\Authentication\Token\AuthenticationToken;
use iikiti\CMS\Controller\Page\ImpersonationWebController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\DynamicRoleHierarchy;
use iikiti\CMS\Security\Impersonation\ImpersonationContext;
use iikiti\CMS\Security\Impersonation\ImpersonationManager;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class ImpersonationWebControllerTest extends TestCase
{
	public function testActivateRejectsMfaPendingSession(): void
	{
		$user = $this->makeUser(1, 'superadmin', [0 => ['ROLE_SUPER_ADMIN']]);
		$tokenStorage = new TokenStorage();
		$proxy = new AuthenticationToken(['ROLE_SUPER_ADMIN']);
		$proxy->setAssociatedToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));
		$tokenStorage->setToken($proxy);

		$controller = $this->createController($user, $tokenStorage, mfaAllowed: true);
		$request = Request::create('/admin/impersonation/activate', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"activationToken":"imp1_abc"}');

		$response = $controller->activate($request);
		self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
	}

	public function testActivateRejectsNonGlobalAdmin(): void
	{
		$user = $this->makeUser(2, 'siteadmin', [1 => ['ROLE_ADMIN']]);
		$controller = $this->createController($user, new TokenStorage(), mfaAllowed: true);
		$request = Request::create('/admin/impersonation/activate', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"activationToken":"imp1_abc"}');

		$response = $controller->activate($request);
		self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
	}

	public function testActivateRejectsNonJsonAndInvalidCsrf(): void
	{
		$user = $this->makeUser(1, 'superadmin', [0 => ['ROLE_SUPER_ADMIN']]);
		$controller = $this->createController($user, new TokenStorage(), mfaAllowed: true, validCsrf: false);

		$nonJson = Request::create('/admin/impersonation/activate', 'POST', server: ['CONTENT_TYPE' => 'text/plain'], content: 'activationToken=imp1_abc');
		self::assertSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $controller->activate($nonJson)->getStatusCode());

		$badCsrf = Request::create('/admin/impersonation/activate', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'wrong'], content: '{"activationToken":"imp1_abc"}');
		self::assertSame(Response::HTTP_FORBIDDEN, $controller->activate($badCsrf)->getStatusCode());
	}

	public function testActivateSucceedsAndStoresSessionKeyWhileClearingCachedApiToken(): void
	{
		$user = $this->makeUser(1, 'superadmin', [0 => ['ROLE_SUPER_ADMIN']]);
		$context = new ImpersonationContext(
			sessionId: 77,
			actorUserId: 1,
			actorUsername: 'superadmin',
			targetUserId: 5,
			targetUsername: 'editor',
			expiresAt: new \DateTimeImmutable('+15 minutes'),
			reason: 'Support ticket',
		);

		$manager = $this->createStub(ImpersonationManager::class);
		$manager->method('verifyActivationToken')->willReturn($context);

		$controller = $this->createController($user, new TokenStorage(), mfaAllowed: true, validCsrf: true, manager: $manager);
		$session = new Session(new MockArraySessionStorage());
		$session->set(ImpersonationManager::API_TOKEN_SESSION_KEY, ['sessionId' => 1, 'token' => 'stale']);

		$request = Request::create(
			'/admin/impersonation/activate',
			'POST',
			server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'valid'],
			content: '{"activationToken":"imp1_valid"}',
		);
		$request->setSession($session);

		$response = $controller->activate($request);
		self::assertSame(Response::HTTP_OK, $response->getStatusCode());
		self::assertSame(77, $session->get(ImpersonationManager::SESSION_KEY));
		self::assertNull($session->get(ImpersonationManager::API_TOKEN_SESSION_KEY));
		self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
	}

	public function testExitRejectsInvalidCsrfAndClearsSessionWhenValid(): void
	{
		$user = $this->makeUser(1, 'superadmin', [0 => ['ROLE_SUPER_ADMIN']]);
		$badController = $this->createController($user, new TokenStorage(), mfaAllowed: true, validCsrf: false);
		$badRequest = Request::create('/admin/impersonation/exit', 'POST', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'bad']);
		self::assertSame(Response::HTTP_FORBIDDEN, $badController->exit($badRequest)->getStatusCode());

		$manager = $this->createMock(ImpersonationManager::class);
		$manager->expects(self::once())->method('endSession')->with(77, 'manual_exit')->willReturn(true);

		$okController = $this->createController($user, new TokenStorage(), mfaAllowed: true, validCsrf: true, manager: $manager);
		$session = new Session(new MockArraySessionStorage());
		$session->set(ImpersonationManager::SESSION_KEY, 77);
		$session->set(ImpersonationManager::API_TOKEN_SESSION_KEY, ['sessionId' => 77, 'token' => 'v2_imp']);

		$okRequest = Request::create('/admin/impersonation/exit', 'POST', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'valid']);
		$okRequest->setSession($session);

		$response = $okController->exit($okRequest);
		self::assertSame(Response::HTTP_OK, $response->getStatusCode());
		self::assertNull($session->get(ImpersonationManager::SESSION_KEY));
		self::assertNull($session->get(ImpersonationManager::API_TOKEN_SESSION_KEY));
	}

	private function createController(
		User $user,
		TokenStorage $tokenStorage,
		bool $mfaAllowed = false,
		bool $validCsrf = true,
		?ImpersonationManager $manager = null,
	): ImpersonationWebController {
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($user);
		$security->method('isGranted')->willReturn($mfaAllowed);

		$mfaGate = new MfaAuthenticationGate($security, $tokenStorage);
		$siteRepo = $this->createStub(SiteRepository::class);
		$siteRepo->method('findAll')->willReturn([]);
		$roleHierarchy = new RoleHierarchy(new DynamicRoleHierarchy()->getMergedHierarchy());
		$siteAccessPolicy = new SiteAccessPolicy($siteRepo, $roleHierarchy);

		$csrf = $this->createStub(CsrfTokenManagerInterface::class);
		$csrf->method('isTokenValid')->willReturnCallback(static fn (CsrfToken $t): bool => $validCsrf);

		$apiTokens = new ApiSessionTokenProvider(
			new BusinessApiClient($this->createStub(\Symfony\Contracts\HttpClient\HttpClientInterface::class), 'http://127.0.0.1', 'test'),
		);

		return new ImpersonationWebController(
			$security,
			$manager ?? $this->createStub(ImpersonationManager::class),
			$apiTokens,
			$csrf,
			$mfaGate,
			$siteAccessPolicy,
		);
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
