<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ControlPlane;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Runtime\RuntimeModeGuardSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class RuntimeModeGuardSubscriberTest extends TestCase
{
	public function testSiteRuntimeBlocksGlobalFleetExternalPluginAndFormatBypassRoutes(): void
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('fetchOne')->willReturn('managed');

		$subscriber = new RuntimeModeGuardSubscriber(
			new RuntimeModeContext('site_runtime', '01950000-0000-7000-8000-000000000001'),
			$connection,
			new DatabaseTableNameResolver($connection),
		);

		$kernel = $this->createStub(HttpKernelInterface::class);

		foreach ([
			['POST', '/api/sites'],
			['POST', '/api/sites/'],
			['POST', '/api/sites.json'],
			['PUT', '/api/sites/42'],
			['PATCH', '/api/sites/42.jsonld'],
			['DELETE', '/api/sites/42'],
			['PUT', '/api/admin/settings/application/core'],
			['GET', '/api/admin/control-plane/runtimes'],
			['POST', '/api/admin/plugins/install'],
			['POST', '/api/admin/plugins/external/upload'],
			['PUT', '/api/admin/plugins/configure'],
			['PUT', '/api/site/1/content-optimization/activation'],
		] as [$method, $uri]) {
			$event = new RequestEvent($kernel, Request::create($uri, $method), HttpKernelInterface::MAIN_REQUEST);
			try {
				$subscriber->onKernelRequest($event);
				self::fail(sprintf('Expected AccessDeniedHttpException for %s %s', $method, $uri));
			} catch (AccessDeniedHttpException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAllowsControlPlaneInternalEndpointsOnSiteRuntime(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::never())->method('fetchAllAssociative');

		$subscriber = new RuntimeModeGuardSubscriber(
			new RuntimeModeContext('site_runtime', '01950000-0000-7000-8000-000000000001'),
			$connection,
			new DatabaseTableNameResolver($connection),
		);

		$kernel = $this->createStub(HttpKernelInterface::class);
		$event = new RequestEvent($kernel, Request::create('/_cp/runtime/health', 'GET'), HttpKernelInterface::MAIN_REQUEST);
		$subscriber->onKernelRequest($event);
		$this->addToAssertionCount(1);
	}
}
