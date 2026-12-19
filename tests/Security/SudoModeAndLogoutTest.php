<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Api\ApiSessionTokenProvider;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Authentication\Token\AuthenticationToken;
use iikiti\CMS\Controller\Page\AuthenticationController;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\RouteContextClassifier;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use iikiti\CMS\Security\AccessHandler;
use iikiti\CMS\Security\ApiTokenManager;
use iikiti\CMS\Security\LogoutResponseSubscriber;
use iikiti\CMS\Security\SessionApiTokenCacheSubscriber;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Security\TargetPathStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final class SudoModeAndLogoutTest extends TestCase
{
	public function testLogoutResponseSubscriberRedirectsHtmlAndPreservesJson204(): void
	{
		$subscriber = new LogoutResponseSubscriber();

		$htmlRequest = Request::create('/api/auth/logout', 'POST');
		$htmlEvent = new LogoutEvent($htmlRequest, null);
		$subscriber($htmlEvent);

		$htmlResponse = $htmlEvent->getResponse();
		self::assertInstanceOf(RedirectResponse::class, $htmlResponse);
		self::assertSame('/', $htmlResponse->getTargetUrl());

		$jsonRequest = Request::create('/api/auth/logout', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
		$jsonEvent = new LogoutEvent($jsonRequest, null);
		$subscriber($jsonEvent);

		$jsonResponse = $jsonEvent->getResponse();
		self::assertInstanceOf(Response::class, $jsonResponse);
		self::assertSame(Response::HTTP_NO_CONTENT, $jsonResponse->getStatusCode());
	}

	public function testLogoutPageRouteIsSiteIndependentAndHandlesAuthState(): void
	{
		$classifier = new RouteContextClassifier();
		self::assertTrue($classifier->matchesSiteIndependentRoute('html_logout_page', '/logout', 'api', false));

		$anonymousSecurity = self::createStub(Security::class);
		$anonymousSecurity->method('getUser')->willReturn(null);
		$anonymousContainer = self::createStub(\Psr\Container\ContainerInterface::class);
		$anonymousController = new AuthenticationController($anonymousSecurity, $anonymousContainer);

		$anonResponse = $anonymousController->html_logout();
		self::assertInstanceOf(RedirectResponse::class, $anonResponse);
		self::assertSame('/', $anonResponse->getTargetUrl());

		$authSecurity = self::createStub(Security::class);
		$authSecurity->method('getUser')->willReturn(new InMemoryUser('admin', null, ['ROLE_ADMIN']));
		$twig = $this->createMock(\Twig\Environment::class);
		$twig->expects(self::once())->
			method('render')->
			with('logout.twig', ['doc' => ['title' => 'Sign out']])->
			willReturn('<form method="post" action="/api/auth/logout"><input type="hidden" name="_csrf_token" value="tok"></form>');
		$authContainer = self::createStub(\Psr\Container\ContainerInterface::class);
		$authContainer->method('has')->willReturnCallback(static fn (string $id): bool => 'twig' === $id);
		$authContainer->method('get')->willReturnCallback(static fn (string $id): mixed => 'twig' === $id ? $twig : null);
		$authController = new AuthenticationController($authSecurity, $authContainer);

		$authResponse = $authController->html_logout();
		self::assertSame(Response::HTTP_OK, $authResponse->getStatusCode());
		self::assertSame('no-store, private', $authResponse->headers->get('Cache-Control'));
		self::assertStringContainsString('name="_csrf_token"', (string) $authResponse->getContent());
	}

	public function testSudoModeGuardThrowsAccessDecisionThatAccessHandlerConvertsTo403Json(): void
	{
		$vote = new Vote();
		$vote->result = VoterInterface::ACCESS_DENIED;
		$vote->requestReAuthentication(AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY);
		$decision = new AccessDecision();
		$decision->isGranted = false;
		$decision->votes = [$vote];

		$security = $this->createMock(Security::class);
		$security->expects(self::once())->
			method('getAccessDecision')->
			with(AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY)->
			willReturn($decision);
		$security->method('getToken')->willReturn(
			new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']),
		);

		$guard = new SudoModeGuard($security);

		try {
			$guard->requireRecentAuthentication();
			self::fail('Expected AccessDeniedException when recent authentication is denied.');
		} catch (AccessDeniedException $exception) {
			self::assertSame([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY], $exception->getAttributes());
			self::assertSame($decision, $exception->getAccessDecision());

			$router = self::createStub(RouterInterface::class);
			$router->method('generate')->willReturnCallback(
				static fn (string $name): string => 'html_login' === $name ? '/login' : '/',
			);

			$handler = new AccessHandler(
				$security,
				$router,
				new RequestStack(),
				new TargetPathStorage(new RequestStack()),
			);

			$response = $handler->handle(Request::create('/api/admin/plugins', 'POST'), $exception);
			self::assertNotNull($response);
			self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
			self::assertSame([
				'error' => 'Recent authentication required.',
				'code' => 'reauthentication_required',
				'reauthUrl' => '/login',
			], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
		}
	}

	public function testApiTokenNormalizesAuthenticationProofs(): void
	{
		$token = new ApiToken();
		self::assertSame([], $token->getAuthenticationProofs());

		$token->setAuthenticationProofs([
			AuthenticationMethod::PASSWORD => 1_700_000_100,
			'invalid' => 'not-an-int',
		]);

		self::assertSame([AuthenticationMethod::PASSWORD => 1_700_000_100], $token->getAuthenticationProofs());
	}

	public function testApiTokenManagerRotatesBearerSecretWhenProofsUpgradeAndReusesOtherwise(): void
	{
		$user = new User();
		new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id')->setValue($user, 77);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'alice');

		$existingRaw = ApiToken::TOKEN_PREFIX.str_repeat('a', 64);
		$existing = new ApiToken();
		$existing->setToken($existingRaw);
		$existing->setExpiresAt(new \DateTimeImmutable()->modify('+30 minutes'));
		$existing->setAuthenticationProofs([AuthenticationMethod::PASSWORD => 1_700_000_100]);

		$repo = self::createStub(ApiTokenRepository::class);
		$repo->method('findOneBy')->willReturn($existing);
		$repo->method('findBy')->willReturn([]);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($repo);
		$em->expects(self::once())->method('remove')->with(self::identicalTo($existing));
		$em->expects(self::once())->method('persist')->with(self::isInstanceOf(ApiToken::class));
		$em->expects(self::exactly(2))->method('flush');

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::exactly(2))->method('record');

		$session = new Session(new MockArraySessionStorage());
		$session->set('_iikiti_ephemeral_api_token', ['userId' => 77, 'token' => $existingRaw]);
		$req = Request::create('/admin');
		$req->setSession($session);
		$stack = new RequestStack();
		$stack->push($req);

		$manager = new ApiTokenManager($em, $audit, $stack);

		// Same/older proof timestamp -> reuses existing token without rotation or DB writes.
		$reused = $manager->getOrCreateToken($user, [AuthenticationMethod::PASSWORD => 1_700_000_100]);
		self::assertSame($existing, $reused);

		// Upgraded proof timestamp -> revokes old token, records audit entries, and mints a fresh secret.
		$rotated = $manager->getOrCreateToken($user, [
			AuthenticationMethod::PASSWORD => 1_700_000_200,
			AuthenticationMethod::MULTIPLE_FACTORS => 1_700_000_200,
		]);
		self::assertNotSame($existing, $rotated);
		self::assertNotSame($existing->getToken(), $rotated->getToken());
		self::assertSame([
			AuthenticationMethod::PASSWORD => 1_700_000_200,
			AuthenticationMethod::MULTIPLE_FACTORS => 1_700_000_200,
		], $rotated->getAuthenticationProofs());
	}

	public function testAuthenticationTokenMergesProofsWhilePendingWithoutClobberingFresherTimestamps(): void
	{
		$inner = new UsernamePasswordToken(new InMemoryUser('alice', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']);
		$inner->setAuthenticationProofs([AuthenticationMethod::PASSWORD => 1_700_000_500]);

		$proxy = new AuthenticationToken(['ROLE_ADMIN']);
		$proxy->setAssociatedToken($inner);
		$proxy->setAuthenticationProofs([AuthenticationMethod::PASSWORD => 1_700_000_500]);

		// While unauthenticated, getAuthenticationProofs() returns [] (withheld from voters),
		// but merging an older/empty array must not drop the stored 1_700_000_500 timestamp.
		$proxy->setAuthenticationProofs([AuthenticationMethod::PASSWORD => 1_700_000_100]);
		self::assertSame([], $proxy->getAuthenticationProofs());

		$proxy->setAuthenticationProofs([AuthenticationMethod::MULTIPLE_FACTORS => 1_700_000_600]);
		$proxy->setIsAuthenticated(true);

		self::assertSame([
			AuthenticationMethod::PASSWORD => 1_700_000_500,
			AuthenticationMethod::MULTIPLE_FACTORS => 1_700_000_600,
		], $proxy->getAuthenticationProofs());
	}

	public function testSessionApiTokenCacheSubscriberClearsCachedTokenOnLoginSuccess(): void
	{
		$subscriber = new SessionApiTokenCacheSubscriber();

		$session = new Session(new MockArraySessionStorage());
		$session->set(ApiSessionTokenProvider::SESSION_CACHE_KEY, ['token' => 'stale']);
		$request = Request::create('/api/auth/login', 'POST');
		$request->setSession($session);

		$user = new InMemoryUser('alice', null, ['ROLE_ADMIN']);
		$token = new UsernamePasswordToken($user, 'main', ['ROLE_ADMIN']);
		$event = new LoginSuccessEvent(
			self::createStub(AuthenticatorInterface::class),
			new \Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport(
				new \Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge('alice', static fn (): InMemoryUser => $user),
			),
			$token,
			$request,
			null,
			'main',
		);

		$subscriber($event);
		self::assertFalse($session->has(ApiSessionTokenProvider::SESSION_CACHE_KEY));
	}

	public function testRouteContextClassifierMatchesPublicSiteAssetRoutes(): void
	{
		$classifier = new RouteContextClassifier();
		foreach (['api_public_site_asset_file', 'api_public_site_asset_signed_file'] as $routeName) {
			self::assertTrue($classifier->matchesPublicSiteAssetRoute($routeName));
			self::assertFalse($classifier->matchesPublicRenderOrAssetRoute($routeName));
			self::assertFalse($classifier->matchesStatelessForwardedHostRoute($routeName, '/api/public/sites/example.com/assets/tok/original'));
		}
		self::assertTrue($classifier->matchesPublicRenderOrAssetRoute('api_public_asset_file'));
		self::assertTrue($classifier->matchesStatelessForwardedHostRoute('api_public_asset_signed_file', '/api/public/assets/signed/tok/original'));
	}
}
