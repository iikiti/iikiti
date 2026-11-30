<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Mcp\ApiTools;
use iikiti\CMS\Mcp\McpApiEndpoint;
use iikiti\CMS\Mcp\McpApiEndpointCatalog;
use iikiti\CMS\Mcp\McpRuntimeGuardSubscriber;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\GuestApiTokenManager;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class McpApiRegistryWiringTest extends KernelTestCase
{
	use ContainerServiceTrait;

	protected function setUp(): void
	{
		parent::setUp();
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);
	}

	public function testAllCallerFacingApiRoutesAppearBehindOnePaginatedCatalog(): void
	{
		static::bootKernel();
		$catalog = self::getService(McpApiEndpointCatalog::class);
		$tools = self::getService(ApiTools::class);

		$allListedIds = [];
		$cursor = null;
		$total = 0;
		do {
			$page = $tools->apiList(cursor: $cursor, limit: 200);
			self::assertFalse($page->isError);
			$total = $page->structuredContent['total'];
			foreach ($page->structuredContent['items'] as $item) {
				$allListedIds[] = $item['id'];
			}
			$cursor = $page->structuredContent['nextCursor'] ?? null;
		} while (is_string($cursor) && '' !== $cursor);

		self::assertGreaterThan(50, $total);
		self::assertCount($total, $allListedIds);
		self::assertContains('iikiti.core.read_users.get.admin_users_list', $allListedIds);
		self::assertContains('iikiti.core.write_jobs.post.api_admin_batch_schedules_create', $allListedIds);
		$apiIds = array_map(static fn (McpApiEndpoint $endpoint): string => $endpoint->id, $catalog->all());
		self::assertGreaterThan(50, count($apiIds));
		foreach (['objects', 'users', 'sites', 'groups', 'roles', 'activity', 'workflows', 'assets', 'templates', 'shells', 'plugins', 'search', 'security'] as $feature) {
			$operations = ['read_'];
			$hasApi = false;
			foreach ($apiIds as $apiId) {
				foreach ($operations as $operation) {
					if (str_starts_with($apiId, 'iikiti.core.'.$operation.$feature.'.')) {
						$hasApi = true;
						break 2;
					}
				}
			}
			self::assertTrue($hasApi, 'Expected API coverage for '.$feature);
		}
		self::assertNotEmpty(array_filter(
			$apiIds,
			static fn (string $apiId): bool => str_starts_with($apiId, 'iikiti.plugin.iikiti-forms.read_forms.'),
		), 'Expected plugin API coverage for forms');
		self::assertContains('iikiti.core.write_settings.post.api_editor_settings_save', $apiIds);

		$userList = $catalog->get('iikiti.core.read_users.get.admin_users_list');
		self::assertNotNull($userList);
		self::assertSame('GET', $userList->method);
		self::assertNotEmpty($catalog->getInputSchema($userList));
		$description = $tools->apiDescribe($userList->id);
		self::assertFalse($description->isError);
		self::assertNotEmpty($description->structuredContent['description']);
		self::assertIsArray($description->structuredContent['outputSchema']);
	}

	public function testMcpHttpEndpointGuardHonorsTheConfiguredSetting(): void
	{
		static::bootKernel();
		new SiteRegistry(new RequestStack(), self::getService(ManagerRegistry::class), self::getService(GuestApiTokenManager::class), 'api');
		$kernel = static::getContainer()->get('kernel');
		self::assertInstanceOf(HttpKernelInterface::class, $kernel);
		$subscriber = self::getService(McpRuntimeGuardSubscriber::class);
		$event = new RequestEvent($kernel, Request::create('/api/mcp'), HttpKernelInterface::MAIN_REQUEST);
		if (true === static::getContainer()->getParameter('mcp_http_enabled')) {
			$subscriber($event);
			self::assertNull($event->getResponse());
		} else {
			$this->expectException(NotFoundHttpException::class);
			$subscriber($event);
		}
	}
}
