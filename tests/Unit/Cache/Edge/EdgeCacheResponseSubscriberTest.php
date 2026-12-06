<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache\Edge;

use iikiti\CMS\Cache\Edge\CdnPurgerRegistry;
use iikiti\CMS\Cache\Edge\EdgeCacheSettings;
use iikiti\CMS\Cache\Edge\LogCdnPurger;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Event\Subscriber\EdgeCacheResponseSubscriber;
use iikiti\CMS\Registry\SiteRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class EdgeCacheResponseSubscriberTest extends TestCase
{
	protected function tearDown(): void
	{
		while (SiteRegistry::hasCurrent()) {
			SiteRegistry::popSite();
		}
	}

	public function testEmitsEdgeHeadersTagHeadersVaryAndEtagForEligibleResponse(): void
	{
		$site = $this->siteWithEdgeEnabled(true);
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, true);
		SiteRegistry::pushSite($site);

		$collector = new RequestCacheTagCollector(new CacheTag(''));
		$collector->addObject(42);
		$collector->capMaxAge(120);

		$subscriber = $this->createSubscriber($collector);
		$request = Request::create('/hello', 'GET');
		$request->attributes->set(EdgeCacheResponseSubscriber::CANDIDATE_ATTRIBUTE, true);
		$response = new Response('<html><body>Hello</body></html>', Response::HTTP_OK, ['Content-Type' => 'text/html; charset=UTF-8']);

		$event = new ResponseEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);
		$subscriber->onKernelResponsePreCsp($event);
		$subscriber->onKernelResponseFinalize($event);

		self::assertSame('max-age=0, public, s-maxage=120, stale-if-error=300, stale-while-revalidate=60', $response->headers->get('Cache-Control'));
		self::assertSame('obj_42,site_7', $response->headers->get('Cache-Tag'));
		self::assertNotNull($response->getEtag());
		self::assertContains('Accept', $response->getVary());
		self::assertContains('Accept-Encoding', $response->getVary());
		self::assertContains('X-Forwarded-Proto', $response->getVary());
	}

	public function testFailsClosedOnCookiesQueryStringSetCookieAndUncacheableMark(): void
	{
		$site = $this->siteWithEdgeEnabled(true);
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, true);
		SiteRegistry::pushSite($site);

		// 1. Any cookie present on request -> ineligible
		$reqWithCookie = Request::create('/hello', 'GET', cookies: ['custom_session' => 'abc']);
		$reqWithCookie->attributes->set(EdgeCacheResponseSubscriber::CANDIDATE_ATTRIBUTE, true);
		$res1 = $this->runEdgeLifecycle($reqWithCookie, new Response('ok', 200));
		self::assertNull($res1->headers->get('Cache-Tag'));

		// 2. Query string without allowlist -> ineligible
		$reqWithQuery = Request::create('/hello?foo=bar', 'GET');
		$reqWithQuery->attributes->set(EdgeCacheResponseSubscriber::CANDIDATE_ATTRIBUTE, true);
		$res2 = $this->runEdgeLifecycle($reqWithQuery, new Response('ok', 200));
		self::assertNull($res2->headers->get('Cache-Tag'));

		// 3. Response Set-Cookie -> ineligible
		$reqClean = Request::create('/hello', 'GET');
		$reqClean->attributes->set(EdgeCacheResponseSubscriber::CANDIDATE_ATTRIBUTE, true);
		$resWithCookie = new Response('ok', 200);
		$resWithCookie->headers->setCookie(Cookie::create('sid', '1'));
		$res3 = $this->runEdgeLifecycle($reqClean, $resWithCookie);
		self::assertNull($res3->headers->get('Cache-Tag'));

		// 4. Collector marked uncacheable -> ineligible
		$collector = new RequestCacheTagCollector(new CacheTag(''));
		$collector->markUncacheable('consent-headers');
		$res4 = $this->runEdgeLifecycle($reqClean, new Response('ok', 200), $collector);
		self::assertNull($res4->headers->get('Cache-Tag'));
	}

	private function runEdgeLifecycle(Request $request, Response $response, ?RequestCacheTagCollector $collector = null): Response
	{
		$subscriber = $this->createSubscriber($collector ?? new RequestCacheTagCollector(new CacheTag('')));
		$event = new ResponseEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);
		$subscriber->onKernelResponsePreCsp($event);
		$subscriber->onKernelResponseFinalize($event);

		return $response;
	}

	private function createSubscriber(RequestCacheTagCollector $collector): EdgeCacheResponseSubscriber
	{
		$logPurger = new LogCdnPurger();
		$locator = new class($logPurger) implements ContainerInterface {
			public function __construct(private readonly LogCdnPurger $purger)
			{
			}

			public function get(string $id): mixed
			{
				return $this->purger;
			}

			public function has(string $id): bool
			{
				return 'log' === $id;
			}
		};

		return new EdgeCacheResponseSubscriber($collector, new CacheTag(''), new CdnPurgerRegistry($locator));
	}

	private function siteWithEdgeEnabled(bool $enabled): Site
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, '7');
		EdgeCacheSettings::fromArray([
			'enabled' => $enabled,
			'purgers' => [['provider' => 'log', 'enabled' => true, 'config' => ['headerFormat' => 'cache_tag']]],
		])->applyToSite($site);

		return $site;
	}
}
