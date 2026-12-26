<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache\Edge;

use iikiti\CMS\Cache\Edge\AnonymousLiveResponsePredicate;
use iikiti\CMS\Cache\Edge\EdgeCacheSettings;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Value\IntranetSiteConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class AnonymousLiveResponsePredicateTest extends TestCase
{
	public function testAllowsAnonymousLiveGet200Response(): void
	{
		$predicate = new AnonymousLiveResponsePredicate();
		$site = $this->createSite();
		$request = Request::create('/docs/intro', Request::METHOD_GET);
		$response = new Response('<html>ok</html>', Response::HTTP_OK);

		self::assertTrue($predicate->isSatisfied($request, $response, $site));
	}

	public function testRejectsIntranetSite(): void
	{
		$predicate = new AnonymousLiveResponsePredicate();
		$site = $this->createSite(intranet: true);
		$request = Request::create('/docs/intro', Request::METHOD_GET);
		$response = new Response('ok', Response::HTTP_OK);

		self::assertFalse($predicate->isSatisfied($request, $response, $site));
	}

	public function testRejectsNonGetOrNon200(): void
	{
		$predicate = new AnonymousLiveResponsePredicate();
		$site = $this->createSite();

		self::assertFalse($predicate->isSatisfied(Request::create('/docs', Request::METHOD_POST), new Response('ok', 200), $site));
		self::assertFalse($predicate->isSatisfied(Request::create('/docs', Request::METHOD_GET), new Response('nf', 404), $site));
		self::assertFalse($predicate->isSatisfied(Request::create('/docs', Request::METHOD_GET), new Response('redir', 302), $site));
	}

	public function testAllowsHeadOnlyWhenFlagEnabled(): void
	{
		$predicate = new AnonymousLiveResponsePredicate();
		$site = $this->createSite();
		$request = Request::create('/docs', Request::METHOD_HEAD);
		$response = new Response('', Response::HTTP_OK);

		self::assertFalse($predicate->isSatisfied($request, $response, $site));
		self::assertTrue($predicate->isSatisfied($request, $response, $site, allowHead: true));
	}

	public function testRejectsAuthenticatedUserAndAuthHeaders(): void
	{
		$site = $this->createSite();
		$response = new Response('ok', Response::HTTP_OK);

		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn(new \Symfony\Component\Security\Core\User\InMemoryUser('alice', 'pass'));
		$predicateWithUser = new AnonymousLiveResponsePredicate($security);
		self::assertFalse($predicateWithUser->isSatisfied(Request::create('/docs', Request::METHOD_GET), $response, $site));

		$predicate = new AnonymousLiveResponsePredicate();
		$reqAuth = Request::create('/docs', Request::METHOD_GET, server: ['HTTP_AUTHORIZATION' => 'Bearer abc']);
		self::assertFalse($predicate->isSatisfied($reqAuth, $response, $site));

		$reqToken = Request::create('/docs', Request::METHOD_GET, server: ['HTTP_X_AUTH_TOKEN' => 'tok']);
		self::assertFalse($predicate->isSatisfied($reqToken, $response, $site));
	}

	public function testRejectsStartedSessionAndSetCookie(): void
	{
		$predicate = new AnonymousLiveResponsePredicate();
		$site = $this->createSite();

		$session = self::createStub(SessionInterface::class);
		$session->method('isStarted')->willReturn(true);
		$reqWithSession = Request::create('/docs', Request::METHOD_GET);
		$reqWithSession->setSession($session);
		self::assertFalse($predicate->isSatisfied($reqWithSession, new Response('ok', 200), $site));

		$resWithCookie = new Response('ok', 200);
		$resWithCookie->headers->setCookie(Cookie::create('sid', '1'));
		self::assertFalse($predicate->isSatisfied(Request::create('/docs', Request::METHOD_GET), $resWithCookie, $site));
	}

	public function testRejectsRequestCookiesOnlyWhenStrictFlagEnabled(): void
	{
		$predicate = new AnonymousLiveResponsePredicate();
		$site = $this->createSite();
		$reqWithCookie = Request::create('/docs', Request::METHOD_GET, cookies: ['consent' => '1']);
		$response = new Response('ok', 200);

		self::assertTrue($predicate->isSatisfied($reqWithCookie, $response, $site, rejectAnyRequestCookie: false));
		self::assertFalse($predicate->isSatisfied($reqWithCookie, $response, $site, rejectAnyRequestCookie: true));
	}

	public function testRejectsPreviewEditorAndRestrictedAttributes(): void
	{
		$predicate = new AnonymousLiveResponsePredicate();
		$site = $this->createSite();
		$response = new Response('ok', 200);

		foreach (['_iikiti_restricted_response', '_iikiti_preview_response', '_iikiti_editor_mode'] as $attr) {
			$req = Request::create('/docs', Request::METHOD_GET);
			$req->attributes->set($attr, true);
			self::assertFalse($predicate->isSatisfied($req, $response, $site), 'Failed for attribute '.$attr);
		}
	}

	public function testRejectsNonLivePublishedContentContext(): void
	{
		$context = new PublishedContentContext();
		$predicate = new AnonymousLiveResponsePredicate(publishedContext: $context);
		$site = $this->createSite();
		$req = Request::create('/docs', Request::METHOD_GET);
		$res = new Response('ok', 200);

		self::assertFalse($predicate->isSatisfied($req, $res, $site));

		$liveResult = $context->runLiveOnly(fn (): bool => $predicate->isSatisfied($req, $res, $site));
		self::assertTrue($liveResult);

		$unfilteredResult = $context->runUnfiltered(fn (): bool => $predicate->isSatisfied($req, $res, $site));
		self::assertFalse($unfilteredResult);
	}

	private function createSite(bool $intranet = false): Site
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, '7');
		EdgeCacheSettings::fromArray(['enabled' => false])->applyToSite($site);
		if ($intranet) {
			$site->getConfiguration()->set('intranet', ['defaultAccessMode' => IntranetSiteConfig::MODE_AUTHENTICATED]);
		}

		return $site;
	}
}
