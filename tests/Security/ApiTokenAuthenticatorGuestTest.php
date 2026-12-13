<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\RouteContextClassifier;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use iikiti\CMS\Security\ApiTokenAuthenticator;
use iikiti\CMS\Security\GuestApiTokenManager;
use iikiti\CMS\Security\GuestApiUser;
use iikiti\Extension\ContentOptimization\RouteContext\ContentOptimizationRouteContextContributor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Debug\UnsupportedReasons;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

final class ApiTokenAuthenticatorGuestTest extends TestCase
{
	public function testGuestCredentialIsAcceptedOnlyForItsPublicSiteRenderRoute(): void
	{
		$manager = new GuestApiTokenManager('test-secret');
		$authenticator = new ApiTokenAuthenticator(self::createStub(ApiTokenRepository::class), $manager);
		$request = Request::create('/api/public/render/pages/about', 'GET');
		$request->headers->set('X-AUTH-TOKEN', $manager->issue('www.example.test'));
		$request->headers->set('X-SITE-HOST', 'www.example.test');

		$passport = $authenticator->authenticate($request);

		self::assertInstanceOf(GuestApiUser::class, $passport->getUser());
	}

	public function testGuestCredentialCanReadSiteScopedRobotsAndSitemapDocuments(): void
	{
		$manager = new GuestApiTokenManager('test-secret');
		$classifier = new RouteContextClassifier([new ContentOptimizationRouteContextContributor()]);
		$authenticator = new ApiTokenAuthenticator(self::createStub(ApiTokenRepository::class), $manager, $classifier);

		foreach (['robots', 'sitemap'] as $document) {
			$request = Request::create('/api/public/content-optimization/'.$document, 'GET');
			$request->headers->set('X-AUTH-TOKEN', $manager->issue('www.example.test'));
			$request->headers->set('X-SITE-HOST', 'www.example.test');

			self::assertInstanceOf(GuestApiUser::class, $authenticator->authenticate($request)->getUser());
		}
	}

	public function testGuestCredentialCannotCallAWriteOrOtherApiOperation(): void
	{
		$manager = new GuestApiTokenManager('test-secret');
		$authenticator = new ApiTokenAuthenticator(self::createStub(ApiTokenRepository::class), $manager);
		$request = Request::create('/api/public/render/pages/about', 'POST');
		$request->headers->set('X-AUTH-TOKEN', $manager->issue('www.example.test'));
		$request->headers->set('X-SITE-HOST', 'www.example.test');
		$this->expectException(CustomUserMessageAuthenticationException::class);

		$authenticator->authenticate($request);
	}

	public function testGuestCredentialCannotBeReplayedForAnotherSite(): void
	{
		$manager = new GuestApiTokenManager('test-secret');
		$authenticator = new ApiTokenAuthenticator(self::createStub(ApiTokenRepository::class), $manager);
		$request = Request::create('/api/public/render/pages/about', 'GET');
		$request->headers->set('X-AUTH-TOKEN', $manager->issue('www.example.test'));
		$request->headers->set('X-SITE-HOST', 'other.example.test');
		$this->expectException(CustomUserMessageAuthenticationException::class);

		$authenticator->authenticate($request);
	}

	public function testRejectsLegacyUserTokensSoTheyCannotOutliveMfaCredentialRotation(): void
	{
		$repository = $this->createMock(ApiTokenRepository::class);
		$repository->expects(self::never())->method('findOneBy');
		$authenticator = new ApiTokenAuthenticator($repository, new GuestApiTokenManager('test-secret'));
		$request = Request::create('/api/admin/menu', 'GET');
		$request->headers->set('X-AUTH-TOKEN', bin2hex(random_bytes(32)));
		$this->expectException(CustomUserMessageAuthenticationException::class);

		$authenticator->authenticate($request);
	}

	public function testAcceptsCurrentVersionUserTokens(): void
	{
		$user = self::createStub(User::class);
		$user->method('getUserIdentifier')->willReturn('admin');
		$token = self::createStub(ApiToken::class);
		$token->method('getUser')->willReturn($user);
		$token->method('isExpired')->willReturn(false);
		$repository = $this->createMock(ApiTokenRepository::class);
		$repository->expects(self::once())->method('findOneBy')->with(['tokenHash' => hash('sha256', ApiToken::TOKEN_PREFIX.'valid-token')])->willReturn($token);
		$authenticator = new ApiTokenAuthenticator($repository, new GuestApiTokenManager('test-secret'));
		$request = Request::create('/api/admin/menu', 'GET');
		$request->headers->set('X-AUTH-TOKEN', ApiToken::TOKEN_PREFIX.'valid-token');

		$passport = $authenticator->authenticate($request);

		$badge = $passport->getBadge(\Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge::class);
		self::assertNotNull($badge);
		self::assertSame('admin', $badge->getUserIdentifier());
	}

	public function testSupportsRecordsUnsupportedReasonWhenHeaderMissing(): void
	{
		$authenticator = new ApiTokenAuthenticator(
			self::createStub(ApiTokenRepository::class),
			new GuestApiTokenManager('test-secret'),
		);
		$reasons = new UnsupportedReasons();
		$request = Request::create('/api/admin/menu', 'GET');
		$request->attributes->set(SecurityRequestAttributes::UNSUPPORTED_REASONS, $reasons);

		self::assertFalse($authenticator->supports($request));
		self::assertSame(['the request has no X-AUTH-TOKEN or delivery Bearer header'], $reasons->all());
	}

	public function testCreateTokenRestoresAuthenticationProofsFromApiToken(): void
	{
		$proofs = [
			AuthenticationMethod::PASSWORD => 1_700_000_100,
			AuthenticationMethod::MULTIPLE_FACTORS => 1_700_000_200,
		];
		$user = self::createStub(User::class);
		$user->method('getUserIdentifier')->willReturn('admin');
		$user->method('getRoles')->willReturn(['ROLE_ADMIN']);
		$token = self::createStub(ApiToken::class);
		$token->method('getUser')->willReturn($user);
		$token->method('isExpired')->willReturn(false);
		$token->method('getAuthenticationProofs')->willReturn($proofs);

		$repository = self::createStub(ApiTokenRepository::class);
		$repository->method('findOneBy')->willReturn($token);

		$authenticator = new ApiTokenAuthenticator($repository, new GuestApiTokenManager('test-secret'));
		$request = Request::create('/api/admin/menu', 'GET');
		$request->headers->set('X-AUTH-TOKEN', ApiToken::TOKEN_PREFIX.'proof-token');

		$passport = $authenticator->authenticate($request);
		$passport->getBadge(\Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge::class)?->
			setUserLoader(static fn (): User => $user);
		$securityToken = $authenticator->createToken($passport, 'api');

		self::assertSame($proofs, $securityToken->getAuthenticationProofs());
	}
}
