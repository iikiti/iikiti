<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\ApiTokenAuthenticator;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final class ApiTokenDbObjectIntegrationTest extends KernelTestCase
{
	use ContainerServiceTrait;

	private EntityManagerInterface $entityManager;

	protected function setUp(): void
	{
		self::bootKernel();
		$this->entityManager = self::getService(EntityManagerInterface::class);
		$this->entityManager->getConnection()->beginTransaction();
	}

	protected function tearDown(): void
	{
		if ($this->entityManager->getConnection()->isTransactionActive()) {
			$this->entityManager->getConnection()->rollBack();
		}
		self::resetSiteRegistry();
		parent::tearDown();
	}

	private static function resetSiteRegistry(): void
	{
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'populated')->setValue(null, false);
		new \ReflectionProperty(SiteRegistry::class, 'siteStack')->setValue(null, new \SplStack());
	}

	public function testTokenIsStoredAsGlobalObjectAndAuthenticatesThroughRepository(): void
	{
		$now = new \DateTimeImmutable();
		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'token-test-'.bin2hex(random_bytes(4)));
		$this->entityManager->persist($user);
		$this->entityManager->flush();

		$tokenValue = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$token = new ApiToken();
		$token->setToken($tokenValue);
		$token->setSiteId(0);
		$token->setCreatedDate($now);
		$token->setUser($user);
		$token->setExpiresAt($now->modify('+1 hour'));
		$this->entityManager->persist($token);
		$this->entityManager->flush();

		self::assertSame(0, $token->getSiteId());
		self::assertSame((string) $user->getId(), (string) $token->getCreatorId());
		$this->entityManager->getRepository(ApiToken::class);

		$this->entityManager->clear();
		$authenticator = self::getService(ApiTokenAuthenticator::class);
		$passport = $authenticator->authenticate(Request::create('/', 'GET', [], [], [], ['HTTP_X_AUTH_TOKEN' => $tokenValue]));
		$badge = $passport->getBadge(UserBadge::class);

		self::assertInstanceOf(UserBadge::class, $badge);
		self::assertSame($user->getUserIdentifier(), $badge->getUserIdentifier());
	}

	public function testHashedTokenAuthorizesForwardedSiteHostInSiteRegistry(): void
	{
		$now = new \DateTimeImmutable();
		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'site-registry-token-'.bin2hex(random_bytes(4)));
		$this->entityManager->persist($user);

		$domain = 'site-registry-'.bin2hex(random_bytes(4)).'.test';
		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$site->setProperties(new ArrayCollection());
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $domain, $user);
		$this->entityManager->persist($site);
		$this->entityManager->flush();

		$tokenValue = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$token = new ApiToken();
		$token->setToken($tokenValue);
		$token->setSiteId(0);
		$token->setCreatedDate($now);
		$token->setUser($user);
		$token->setExpiresAt($now->modify('+1 hour'));
		$this->entityManager->persist($token);
		$this->entityManager->flush();

		$siteId = $site->getId();
		$this->entityManager->clear();

		$request = Request::create('https://api.example.test/api/public/render/home/manifest');
		$request->attributes->set('_route', 'api_public_render_home_manifest');
		$request->headers->set('X-SITE-HOST', $domain);
		$request->headers->set('X-AUTH-TOKEN', $tokenValue);

		$requestStack = self::getService(RequestStack::class);
		$requestStack->push($request);
		try {
			$siteRegistry = self::getService(SiteRegistry::class);
			$siteRegistry->initializeForRequest();

			self::assertSame($siteId, SiteRegistry::getCurrent()->getId());
		} finally {
			$requestStack->pop();
		}
	}
}
