<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ServiceWorker;

use iikiti\CMS\Controller\Page\ServiceWorkerController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\ServiceWorker\ServiceWorkerComposer;
use iikiti\CMS\ServiceWorker\ServiceWorkerFragment;
use iikiti\CMS\ServiceWorker\ServiceWorkerScriptContributorInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ServiceWorkerControllerTest extends TestCase
{
	protected function tearDown(): void
	{
		while (SiteRegistry::hasCurrent()) {
			SiteRegistry::popSite();
		}
	}

	public function testNoStaticShadowFilesExistInPublicDirectory(): void
	{
		$root = dirname(__DIR__, 3);
		self::assertFileDoesNotExist($root.'/public/sw.js');
		self::assertFileDoesNotExist($root.'/public/manifest.webmanifest');
	}

	public function testReturns503NoStoreWhenSiteCannotBeResolved(): void
	{
		$controller = new ServiceWorkerController(
			new ServiceWorkerComposer([]),
		);

		$response = $controller(Request::create('/sw.js', Request::METHOD_GET));
		self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
		self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
	}

	public function testReturns503NoStoreWhenComposerFails(): void
	{
		$this->pushSite(1);
		$broken = new class implements ServiceWorkerScriptContributorInterface {
			public function getKey(): string
			{
				return 'broken';
			}

			public function getPriority(): int
			{
				return 1;
			}

			public function supports(Site $site): bool
			{
				throw new \RuntimeException('boom');
			}

			public function contribute(Site $site): ServiceWorkerFragment
			{
				return new ServiceWorkerFragment('');
			}
		};

		$controller = new ServiceWorkerController(
			new ServiceWorkerComposer([$broken]),
		);

		$response = $controller(Request::create('/sw.js', Request::METHOD_GET));
		self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
		self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
	}

	public function testServesComposedWorkerWithRequiredHeadersAndEtag(): void
	{
		$this->pushSite(1);
		$contributor = new class implements ServiceWorkerScriptContributorInterface {
			public function getKey(): string
			{
				return 'demo';
			}

			public function getPriority(): int
			{
				return 10;
			}

			public function supports(Site $site): bool
			{
				return true;
			}

			public function contribute(Site $site): ServiceWorkerFragment
			{
				return new ServiceWorkerFragment('self.__DEMO__ = 1;', ['v' => 1]);
			}
		};

		$controller = new ServiceWorkerController(
			new ServiceWorkerComposer([$contributor]),
		);

		$response = $controller(Request::create('/sw.js', Request::METHOD_GET));
		self::assertSame(Response::HTTP_OK, $response->getStatusCode());
		self::assertSame('application/javascript; charset=utf-8', $response->headers->get('Content-Type'));
		self::assertSame('/', $response->headers->get('Service-Worker-Allowed'));
		self::assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
		self::assertNotNull($response->getEtag());
		self::assertStringContainsString('self.__DEMO__ = 1;', (string) $response->getContent());

		// Conditional request returns 304 Not Modified
		$conditional = Request::create('/_push/sw.js', Request::METHOD_GET);
		$conditional->headers->set('If-None-Match', (string) $response->getEtag());
		$notModified = $controller($conditional);
		self::assertSame(Response::HTTP_NOT_MODIFIED, $notModified->getStatusCode());
	}

	private function pushSite(int $id): void
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, (string) $id);
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, true);
		SiteRegistry::pushSite($site);
	}
}
