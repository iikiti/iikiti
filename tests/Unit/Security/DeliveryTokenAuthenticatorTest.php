<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\DeliveryToken;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use iikiti\CMS\Repository\Object\DeliveryTokenRepository;
use iikiti\CMS\Security\ApiTokenAuthenticator;
use iikiti\CMS\Security\DeliveryApiUser;
use iikiti\CMS\Security\GuestApiTokenManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

final class DeliveryTokenAuthenticatorTest extends TestCase
{
	protected function tearDown(): void
	{
		while (SiteRegistry::hasCurrent()) {
			SiteRegistry::popSite();
		}
	}

	public function testSupportsBearerDeliveryTokenAndScopesPathsAndMethods(): void
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, '7');
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, true);
		SiteRegistry::pushSite($site);

		$raw = 'dlv_test_token_123';
		$tokenEntity = new DeliveryToken();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($tokenEntity, '99');
		$tokenEntity->setSiteId('7');
		$tokenEntity->setTokenHash(hash('sha256', $raw));

		$apiTokens = self::createStub(ApiTokenRepository::class);
		$guestTokens = new GuestApiTokenManager('test-secret');
		$deliveryTokens = self::createStub(DeliveryTokenRepository::class);
		$deliveryTokens->method('findActiveByHash')->
			willReturnCallback(static fn (string $h, int $s): ?DeliveryToken => hash('sha256', $raw) === $h && 7 === $s ? $tokenEntity : null);

		$authenticator = new ApiTokenAuthenticator($apiTokens, $guestTokens, null, $deliveryTokens);

		// Allowed: GET /api/delivery/v1/content
		$getDelivery = Request::create('/api/delivery/v1/content', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]);
		self::assertTrue($authenticator->supports($getDelivery));
		$passport = $authenticator->authenticate($getDelivery);
		$user = $passport->getUser();
		self::assertInstanceOf(DeliveryApiUser::class, $user);
		self::assertSame([], $user->getRoles());
		$hierarchy = new \Symfony\Component\Security\Core\Role\RoleHierarchy(['ROLE_*' => ['ROLE_USER']]);
		self::assertSame([], $hierarchy->getReachableRoleNames($user->getRoles()));

		// Allowed: POST /api/graphql
		$postGraphQl = Request::create('/api/graphql', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]);
		self::assertInstanceOf(DeliveryApiUser::class, $authenticator->authenticate($postGraphQl)->getUser());

		// Rejected: POST /api/delivery/v1/content and GET /api/admin/users
		foreach ([
			Request::create('/api/delivery/v1/content', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]),
			Request::create('/api/admin/users', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]),
			Request::create('/api/site/7/edge-cache', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]),
		] as $forbidden) {
			try {
				$authenticator->authenticate($forbidden);
				self::fail('Expected delivery token to be rejected on '.$forbidden->getMethod().' '.$forbidden->getPathInfo());
			} catch (CustomUserMessageAuthenticationException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
