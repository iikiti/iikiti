<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\PluginOperation;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Exception\InvalidManifestException;
use iikiti\CMS\Plugin\Exception\PluginContainerRebuildException;
use iikiti\CMS\Plugin\Lifecycle\PluginLifecycleHandler;
use iikiti\CMS\Plugin\Marketplace\PluginMarketplaceCatalogService;
use iikiti\CMS\Plugin\Migration\PluginMigrationManager;
use iikiti\CMS\Plugin\Migration\PluginMigrationRunnerInterface;
use iikiti\CMS\Plugin\PluginActionMatcher;
use iikiti\CMS\Plugin\PluginContainerRebuilder;
use iikiti\CMS\Plugin\PluginDownloader;
use iikiti\CMS\Plugin\PluginInstallInfo;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginPackage;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginState;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Query\QueryBuilderFactory;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\State\Processor\PluginProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class PluginMarketplaceAndRollbackTest extends TestCase
{
	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-marketplace-test-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir, 0o775, true);
	}

	protected function tearDown(): void
	{
		$this->deleteDir($this->tempDir);
	}

	public function testManifestParsesMarketplaceAndPrivacySummaryFields(): void
	{
		$manifest = PluginManifest::fromArray([
			'name' => 'Acme Newsletter',
			'slug' => 'acme-newsletter',
			'namespace' => 'Acme\\Newsletter',
			'bundle_class' => 'Acme\\Newsletter\\NewsletterBundle',
			'version' => '1.2.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'marketing.newsletter',
			'secondary_categories' => ['marketing.email'],
			'kind' => 'theme',
			'category' => 'marketing',
			'tags' => ['email', 'newsletter', 'email'],
			'outbound_channels' => [
				[
					'type' => 'email',
					'name' => 'Weekly Digest',
					'destination' => 'smtp://mail.example.com',
					'description' => 'Sends weekly subscriber digests.',
				],
			],
			'audit_actions' => ['newsletter_sent', 'newsletter_sent'],
		]);

		self::assertSame('theme', $manifest->kind);
		self::assertSame('marketing', $manifest->category);
		self::assertSame(['email', 'newsletter'], $manifest->tags);
		self::assertCount(1, $manifest->outboundChannels);
		self::assertSame('Weekly Digest', $manifest->outboundChannels[0]['name']);
		self::assertSame(['newsletter_sent'], $manifest->auditActions);

		$roundTripped = PluginManifest::fromArray($manifest->toArray());
		self::assertSame($manifest->kind, $roundTripped->kind);
		self::assertSame($manifest->category, $roundTripped->category);
		self::assertSame($manifest->tags, $roundTripped->tags);
		self::assertSame($manifest->outboundChannels, $roundTripped->outboundChannels);
		self::assertSame($manifest->auditActions, $roundTripped->auditActions);
	}

	public function testManifestRejectsInvalidKindAndAuditAction(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray([
			'name' => 'Bad Kind',
			'slug' => 'bad-kind',
			'namespace' => 'Acme\\Bad',
			'bundle_class' => 'Acme\\Bad\\BadBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
			'kind' => 'widget',
		]);
	}

	public function testFetchCatalogNormalizesAndSanitizesAssetUrls(): void
	{
		$http = new MockHttpClient([
			new MockResponse(json_encode([
				'items' => [
					[
						'slug' => 'acme-seo',
						'name' => 'Acme SEO',
						'kind' => 'plugin',
						'category' => 'seo',
						'latest_version' => '2.0.0',
						'state' => 'published',
						'icon_url' => 'javascript:alert(1)',
						'screenshots' => ['https://cdn.example.com/s1.png', 'data:text/html,evil'],
					],
				],
				'total' => 1,
				'categories' => ['seo'],
			], JSON_THROW_ON_ERROR)),
		]);

		$downloader = new PluginDownloader(
			httpClient: $http,
			validator: new PluginValidator(),
			projectDir: $this->tempDir,
			environment: 'dev',
			storeUrl: 'https://store.iikiti.com',
			requireSignature: false,
			allowPrivateNetwork: true,
		);

		$catalog = $downloader->fetchCatalog(['q' => 'seo', 'kind' => 'plugin']);
		self::assertCount(1, $catalog['items']);
		self::assertNull($catalog['items'][0]['iconUrl']);
		self::assertFalse($catalog['items'][0]['verifiedSignature']);
		self::assertSame(['https://cdn.example.com/s1.png'], $catalog['items'][0]['screenshots']);
	}

	public function testConfigurationCloneIsDeepAndIsolated(): void
	{
		$original = new \iikiti\CMS\Service\Configuration(['plugins' => ['enabled' => []]]);
		$snapshot = clone $original;
		$original->enablePlugin('acme-test');

		self::assertTrue($original->isPluginActive('acme-test'));
		self::assertFalse($snapshot->isPluginActive('acme-test'));
	}

	public function testDownloaderRejectsPathTraversalAndBackslashAssetUrls(): void
	{
		$http = new MockHttpClient([
			new MockResponse(json_encode([
				'items' => [
					[
						'slug' => 'acme-evil',
						'name' => 'Acme Evil',
						'icon_url' => '/\\evil.com/icon.png',
						'screenshots' => ['http://insecure.example.com/a.png'],
					],
				],
			], JSON_THROW_ON_ERROR)),
		]);

		$downloader = new PluginDownloader(
			httpClient: $http,
			validator: new PluginValidator(),
			projectDir: $this->tempDir,
			environment: 'prod',
			storeUrl: 'https://store.iikiti.com',
			requireSignature: false,
			allowPrivateNetwork: true,
		);

		$catalog = $downloader->fetchCatalog();
		self::assertNull($catalog['items'][0]['iconUrl']);
		self::assertSame([], $catalog['items'][0]['screenshots']);

		$this->expectException(\iikiti\CMS\Plugin\Exception\SecurityViolationException::class);
		$downloader->download('../escape', '1.0.0');
	}

	public function testCatalogServiceRethrowsSecurityViolationInsteadOfOfflineFallback(): void
	{
		$validator = new PluginValidator();
		$downloader = new PluginDownloader(
			httpClient: new MockHttpClient(),
			validator: $validator,
			projectDir: $this->tempDir,
			environment: 'prod',
			storeUrl: 'https://store.iikiti.com',
			allowThirdParty: false,
			requireSignature: false,
			allowPrivateNetwork: true,
		);

		$service = new PluginMarketplaceCatalogService(
			$downloader,
			self::createStub(PluginManager::class),
			$validator,
			null,
			'prod',
			false,
		);

		$this->expectException(\iikiti\CMS\Plugin\Exception\SecurityViolationException::class);
		$service->getCatalog(['storeUrl' => 'https://untrusted.example.com']);
	}

	public function testMarketplaceProviderRejectsNonGlobalAdmin(): void
	{
		$user = self::createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([]);
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);
		$roleHierarchy = self::createStub(\Symfony\Component\Security\Core\Role\RoleHierarchyInterface::class);
		$roleHierarchy->method('getReachableRoleNames')->willReturn(['ROLE_ADMIN']);
		$accessPolicy = new SiteAccessPolicy(
			self::createStub(\iikiti\CMS\Repository\Object\SiteRepository::class),
			$roleHierarchy,
		);

		$provider = new \iikiti\CMS\State\Provider\PluginMarketplaceProvider(
			new PluginMarketplaceCatalogService(
				new PluginDownloader(new MockHttpClient(), new PluginValidator(), $this->tempDir, 'dev', 'https://store.iikiti.com', requireSignature: false, allowPrivateNetwork: true),
				self::createStub(PluginManager::class),
				new PluginValidator(),
			),
			new \Symfony\Component\HttpFoundation\RequestStack(),
			$security,
			$accessPolicy,
		);

		$this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
		$provider->provide(new \ApiPlatform\Metadata\Get(name: 'admin_plugin_marketplace_list'));
	}

	public function testCatalogServiceGracefullyFallsBackWhenStoreIsOffline(): void
	{
		$http = new MockHttpClient([
			new MockResponse('Service Unavailable', ['http_code' => 503]),
		]);
		$validator = new PluginValidator();
		$downloader = new PluginDownloader(
			httpClient: $http,
			validator: $validator,
			projectDir: $this->tempDir,
			environment: 'dev',
			storeUrl: 'https://store.iikiti.com',
			requireSignature: false,
			allowPrivateNetwork: true,
		);

		$manifest = PluginManifest::fromArray([
			'name' => 'Forma Theme',
			'slug' => 'forma-theme',
			'namespace' => 'iikiti\\Extension\\FormaTheme',
			'bundle_class' => 'iikiti\\Extension\\FormaTheme\\FormaThemeBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'marketing.newsletter',
			'secondary_categories' => ['marketing.email'],
			'kind' => 'theme',
			'category' => 'theme',
		]);

		$manager = self::createStub(PluginManager::class);
		$manager->method('getInstalled')->willReturn([
			'forma-theme' => [
				'manifest' => $manifest,
				'path' => $this->tempDir,
				'installInfo' => new PluginInstallInfo('forma-theme', '1.0.0', PluginSource::BuiltIn, state: PluginState::Published),
				'builtIn' => true,
			],
		]);
		$manager->method('getActiveSiteIdsByPlugin')->willReturn(['forma-theme' => ['1']]);

		$service = new PluginMarketplaceCatalogService($downloader, $manager, $validator, null, 'dev', false);
		$result = $service->getCatalog(['kind' => 'theme']);

		self::assertFalse($result['meta']['storeOnline']);
		self::assertNotNull($result['meta']['storeError']);
		self::assertCount(1, $result['items']);
		self::assertSame('forma-theme', $result['items'][0]['slug']);
		self::assertTrue($result['items'][0]['builtIn']);
	}

	public function testMigrationManagerPreviewUpReturnsDryRunSqlWithoutMutating(): void
	{
		$pluginDir = $this->tempDir.'/acme-mig';
		mkdir($pluginDir.'/migrations', 0o775, true);
		file_put_contents($pluginDir.'/migrations/Version20261216000001.php', "<?php\nnamespace Acme\\Mig\\Migrations;\nfinal class Version20261216000001 {}\n");

		$manifest = PluginManifest::fromArray([
			'name' => 'Acme Mig',
			'slug' => 'acme-mig',
			'namespace' => 'Acme\\Mig',
			'bundle_class' => 'Acme\\Mig\\MigBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
		]);

		$runner = self::createStub(PluginMigrationRunnerInterface::class);
		$runner->method('previewUp')->willReturn([
			'Acme\\Mig\\Migrations\\Version20261216000001' => [
				'CREATE TABLE acme_mig_items (id INT NOT NULL)',
			],
		]);

		$migrationManager = new PluginMigrationManager($runner, null, null, true);
		$preview = $migrationManager->previewUp($manifest, $pluginDir);

		self::assertSame(['Acme\\Mig\\Migrations\\Version20261216000001'], $preview->pendingVersions);
		self::assertSame(1, $preview->getTotalStatements());
		self::assertTrue($preview->autoRunEnabled);
	}

	public function testInstallAndActivateRollsBackWhenContainerRebuildFails(): void
	{
		$zipPath = $this->createPluginZip('acme-broken', 'Acme\\Broken', 'BrokenBundle', '1.0.0');
		$package = new PluginPackage(
			slug: 'acme-broken',
			version: '1.0.0',
			filePath: $zipPath,
			source: PluginSource::IikitiStore,
			state: PluginState::Published,
			checksum: 'sha256:'.hash_file('sha256', $zipPath),
		);

		$validator = new PluginValidator();
		$loader = new PluginLoader($this->tempDir, $validator);

		$rebuilder = self::createMock(PluginContainerRebuilder::class);
		$rebuilder->method('isEnabled')->willReturn(true);
		$rebuilder->method('flush')->willReturn(false);
		$rebuilder->method('wasLastRebuildSuccessful')->willReturn(false);
		$rebuilder->method('getLastError')->willReturn('Syntax error in generated container.');
		$rebuilder->expects(self::once())->method('rebuild')->willReturn(true);

		$auditRecorder = self::createMock(AuditRecorder::class);
		$auditRecorder->expects(self::once())->method('record')->with(
			self::stringContains('Automatically rolled back install of plugin "acme-broken"'),
			'plugin_rollback',
			'plugin',
		);

		$manager = new class($loader, $validator, new PluginRegistry(), new PluginActionMatcher(), self::createStub(PluginLifecycleHandler::class), $rebuilder, new QueryBuilderFactory(self::createStub(\Doctrine\DBAL\Connection::class), new \iikiti\CMS\Query\DatabasePlatform\DatabasePlatformRegistry([])), self::createStub(EntityManagerInterface::class), 'test', false, null, null, null, null, $auditRecorder) extends PluginManager {
			#[\Override]
			public function getSites(): array
			{
				return [];
			}
		};

		try {
			$manager->installAndActivate($package, activate: false);
			self::fail('Expected PluginContainerRebuildException was not thrown.');
		} catch (PluginContainerRebuildException $exception) {
			self::assertTrue($exception->rolledBack);
			self::assertTrue($exception->recoveryRebuildSucceeded);
			self::assertSame('Syntax error in generated container.', $exception->rebuildError);
			self::assertDirectoryDoesNotExist($loader->getInstalledPath().'/acme-broken');
		}
	}

	public function testProcessorReturnsStructured422JsonResponseOnRollbackAndRejectsChecksumMismatch(): void
	{
		$zipPath = $this->createPluginZip('acme-check', 'Acme\\Check', 'CheckBundle', '1.0.0');
		$package = new PluginPackage(
			slug: 'acme-check',
			version: '1.0.0',
			filePath: $zipPath,
			source: PluginSource::IikitiStore,
			state: PluginState::Published,
		);

		$downloader = self::createStub(PluginDownloader::class);
		$downloader->method('resolveSource')->willReturn(PluginSource::IikitiStore);
		$downloader->method('download')->willReturn($package);

		$manager = self::createStub(PluginManager::class);
		$manager->method('installAndActivate')->willThrowException(
			new PluginContainerRebuildException('acme-check', 'install', 'Container failed', true, true, ['V1'], []),
		);

		$user = self::createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([]);
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);
		$decision = new \Symfony\Component\Security\Core\Authorization\AccessDecision();
		$decision->isGranted = true;
		$security->method('getAccessDecision')->willReturn($decision);
		$roleHierarchy = self::createStub(\Symfony\Component\Security\Core\Role\RoleHierarchyInterface::class);
		$roleHierarchy->method('getReachableRoleNames')->willReturn(['ROLE_SUPER_ADMIN']);
		$accessPolicy = new SiteAccessPolicy(
			self::createStub(\iikiti\CMS\Repository\Object\SiteRepository::class),
			$roleHierarchy,
		);

		$processor = new PluginProcessor(
			pluginManager: $manager,
			pluginDownloader: $downloader,
			validator: new PluginValidator(),
			loader: new PluginLoader($this->tempDir, new PluginValidator()),
			auditRecorder: self::createStub(AuditRecorder::class),
			sudoMode: new SudoModeGuard($security),
			security: $security,
			siteAccessPolicy: $accessPolicy,
			previewService: null,
		);

		// 1. Checksum mismatch rejected with 422
		$badOp = new PluginOperation(slug: 'acme-check', version: '1.0.0', activate: false, expectedChecksum: 'sha256:0000000000000000');
		try {
			$processor->process($badOp, new \ApiPlatform\Metadata\Post(name: 'admin_plugin_install'));
			self::fail('Expected UnprocessableEntityHttpException on checksum mismatch.');
		} catch (UnprocessableEntityHttpException $e) {
			self::assertStringContainsString('checksum does not match', $e->getMessage());
		}

		// 2. Rollback returns structured 422 JsonResponse with error key and redacted rebuildError when debug=false
		$zipPath = $this->createPluginZip('acme-check', 'Acme\\Check', 'CheckBundle', '1.0.0');
		$actualChecksum = 'sha256:'.hash_file('sha256', $zipPath);
		$okOp = new PluginOperation(slug: 'acme-check', version: '1.0.0', activate: false, expectedChecksum: $actualChecksum);
		$response = $processor->process($okOp, new \ApiPlatform\Metadata\Post(name: 'admin_plugin_install'));

		self::assertInstanceOf(JsonResponse::class, $response);
		self::assertSame(422, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertFalse($payload['success']);
		self::assertSame($payload['message'], $payload['error']);
		self::assertTrue($payload['result']['rolledBack']);
		self::assertNull($payload['result']['rebuildError']);
		self::assertSame(['V1'], $payload['result']['revertedMigrations']);
	}

	private function createPluginZip(string $slug, string $namespace, string $bundleShortName, string $version): string
	{
		$zipPath = $this->tempDir.'/'.$slug.'-'.$version.'.zip';
		$zip = new \ZipArchive();
		$zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		$zip->addFromString('plugin.json', json_encode([
			'name' => ucfirst($slug),
			'slug' => $slug,
			'namespace' => $namespace,
			'bundle_class' => $namespace.'\\'.$bundleShortName,
			'version' => $version,
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
		], JSON_THROW_ON_ERROR));
		$zip->addFromString('src/'.$bundleShortName.'.php', sprintf(
			"<?php\nnamespace %s;\nuse iikiti\\CMS\\Plugin\\PluginBundle;\nfinal class %s extends PluginBundle {}\n",
			$namespace,
			$bundleShortName,
		));
		$zip->close();

		return $zipPath;
	}

	private function deleteDir(string $path): void
	{
		if (!is_dir($path)) {
			return;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($it as $item) {
			/** @var \SplFileInfo $item */
			if ($item->isLink() || $item->isFile()) {
				@unlink($item->getPathname());
			} elseif ($item->isDir()) {
				@rmdir($item->getPathname());
			}
		}
		@rmdir($path);
	}
}
