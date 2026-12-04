<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Redirects;

use iikiti\Extension\Redirects\Service\RedirectControllerTargetRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

final class RedirectControllerTargetRegistryTest extends TestCase
{
	public function testOptInByDefaultAndRespectsOptOutAndSecurityExclusions(): void
	{
		$collection = new RouteCollection();
		$collection->add('public_sitemap', new Route(
			'/sitemap.xml',
			['_controller' => 'iikiti\\Extension\\ContentOptimization\\Controller\\Page\\PublicDiscoveryController::sitemap'],
			[],
			[],
			'',
			[],
			['GET', 'HEAD'],
		));
		$collection->add('custom_invokable', new Route(
			'/archive/{year}',
			['_controller' => 'Acme\\Plugin\\Blog\\Controller\\ArchiveController', 'page' => 1, '_format' => 'html'],
			['year' => '\d{4}'],
			[],
			'',
			[],
			['GET'],
		));
		$collection->add('opted_out', new Route(
			'/secret-helper',
			['_controller' => 'Acme\\Plugin\\Blog\\Controller\\HelperController::run'],
			[],
			['redirect_optout' => true],
			'',
			[],
			['GET'],
		));
		$collection->add('api_route', new Route(
			'/api/public/ping',
			['_controller' => 'iikiti\\CMS\\Controller\\Api\\PingController::ping'],
			[],
			[],
			'',
			[],
			['GET'],
		));
		$collection->add('admin_route', new Route(
			'/admin/dashboard',
			['_controller' => 'iikiti\\CMS\\Controller\\Page\\AdminController::index'],
			[],
			[],
			'',
			[],
			['GET'],
		));
		$collection->add('post_only', new Route(
			'/submit',
			['_controller' => 'Acme\\Plugin\\Blog\\Controller\\SubmitController::post'],
			[],
			[],
			'',
			[],
			['POST'],
		));
		$collection->add('page', new Route(
			'/{path}',
			['_controller' => 'iikiti\\CMS\\Controller\\Page\\ObjectController::page'],
			['path' => '.+'],
			[],
			'',
			[],
			['GET'],
		));
		$collection->add('_internal_error', new Route(
			'/error',
			['_controller' => 'iikiti\\CMS\\Controller\\ErrorController::show'],
		));
		$collection->add('host_scoped', new Route(
			'/host-only',
			['_controller' => 'Acme\\Plugin\\Blog\\Controller\\HostController::show'],
			[],
			[],
			'special.example.com',
			[],
			['GET'],
		));
		$collection->add('asset_route', new Route(
			'/assets/{token}',
			['_controller' => 'iikiti\\CMS\\Controller\\DigitalAssetFileController::serve'],
			[],
			[],
			'',
			[],
			['GET'],
		));
		$collection->add('single_segment_default', new Route(
			'/items/{slug}',
			['_controller' => 'Acme\\Plugin\\Blog\\Controller\\ItemController::show'],
			[],
			[],
			'',
			[],
			['GET'],
		));

		$router = self::createStub(RouterInterface::class);
		$router->method('getRouteCollection')->willReturn($collection);

		$registry = new RedirectControllerTargetRegistry($router);
		$all = $registry->all();

		self::assertCount(3, $all);

		$singleSeg = $registry->get('single_segment_default');
		self::assertNotNull($singleSeg);
		self::assertSame(['slug' => '[^/]+'], $singleSeg->requirements);

		self::assertNull($registry->get('host_scoped'));
		self::assertNull($registry->get('asset_route'));

		$sitemap = $registry->get('public_sitemap');
		self::assertNotNull($sitemap);
		self::assertSame('PublicDiscoveryController', $sitemap->controllerName);
		self::assertSame('sitemap', $sitemap->methodName);
		self::assertSame('/sitemap.xml', $sitemap->path);
		self::assertSame('ContentOptimization', $sitemap->group);

		$invokable = $registry->get('custom_invokable');
		self::assertNotNull($invokable);
		self::assertSame('ArchiveController', $invokable->controllerName);
		self::assertSame('__invoke', $invokable->methodName);
		self::assertSame('html', $invokable->format);
		self::assertSame(['page' => 1], $invokable->defaults);
		self::assertSame(['year' => '\d{4}'], $invokable->requirements);
		self::assertCount(2, $invokable->parameters);
		self::assertTrue($invokable->parameters[0]['required']);
		self::assertFalse($invokable->parameters[1]['required']);

		// Excluded routes must not be returned
		self::assertNull($registry->get('opted_out'));
		self::assertNull($registry->get('api_route'));
		self::assertNull($registry->get('admin_route'));
		self::assertNull($registry->get('post_only'));
		self::assertNull($registry->get('page'));
		self::assertNull($registry->get('_internal_error'));

		// Search matches controller name, method name, route name, and path
		self::assertCount(1, $registry->all('sitemap.xml'));
		self::assertCount(1, $registry->all('ArchiveController'));
		self::assertCount(1, $registry->all('__invoke'));
	}
}
