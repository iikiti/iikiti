<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\SecretSiteKey;
use iikiti\CMS\Enum\UserRoleEnum;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\CMS\Secrets\SiteMasterKeyManager;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\SemanticSearch\Controller\Api\Admin\SemanticSearchAdminController;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderRegistry;
use iikiti\Extension\SemanticSearch\Embedding\OpenAiCompatibleEmbeddingProvider;
use iikiti\Extension\SemanticSearch\Message\BackfillSearchEmbeddings;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SemanticSearchAdminControllerTest extends TestCase
{
	public function testSiteScopedAdminIsDenied(): void
	{
		$user = $this->createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([]);

		['controller' => $controller] = $this->createControllerBundle($user, pluginActive: true);

		$this->expectException(AccessDeniedException::class);
		$controller->getConfig();
	}

	public function testInactivePluginReturnsNotFound(): void
	{
		$user = $this->createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([UserRoleEnum::from('ROLE_SUPER_ADMIN')]);

		['controller' => $controller] = $this->createControllerBundle($user, pluginActive: false);

		$this->expectException(NotFoundHttpException::class);
		$controller->getConfig();
	}

	public function testUpdateConfigStoresSecretViaSecretsApiAndAuditsWithoutLeakingKey(): void
	{
		$user = $this->createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([UserRoleEnum::from('ROLE_SUPER_ADMIN')]);

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::once())->method('record')->with(
			self::anything(),
			'updated_configuration',
			'Application',
			self::anything(),
			null,
			null,
			self::callback(static fn (array $details): bool => true === ($details['apiKeyUpdated'] ?? false)),
		);

		[
			'controller' => $controller,
			'app' => $app,
			'secretsApi' => $secretsApi,
		] = $this->createControllerBundle($user, pluginActive: true, audit: $audit);

		$request = Request::create(
			'/api/admin/plugins/iikiti-semantic-search/config',
			'PUT',
			[],
			[],
			[],
			[],
			json_encode([
				'provider' => 'openai',
				'model' => 'text-embedding-3-small',
				'dimensions' => 1536,
				'apiKey' => 'sk-live-secret',
				'visionCaptioningEnabled' => false,
			], JSON_THROW_ON_ERROR),
		);

		$response = $controller->updateConfig($request);
		self::assertSame(200, $response->getStatusCode());
		self::assertSame('sk-live-secret', $secretsApi->get($app, SemanticSearchConfig::API_KEY_SECRET_PROPERTY));
		$payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertArrayNotHasKey('apiKey', $payload['config']);
		self::assertStringNotContainsString('sk-live-secret', (string) $response->getContent());
	}

	public function testBackfillInitializesAndDispatchesAsyncMessages(): void
	{
		$user = $this->createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([UserRoleEnum::from('ROLE_SUPER_ADMIN')]);

		$bus = $this->createMock(MessageBusInterface::class);
		$bus->expects(self::once())->method('dispatch')->with(
			self::callback(static fn (object $m): bool => $m instanceof BackfillSearchEmbeddings && 'frontend' === $m->indexSlug),
		)->willReturn(new Envelope(new \stdClass()));

		['controller' => $controller] = $this->createControllerBundle($user, pluginActive: true, bus: $bus, envApiKey: 'sk-test');
		$response = $controller->triggerBackfill(Request::create(
			'/api/admin/plugins/iikiti-semantic-search/backfill',
			'POST',
			[],
			[],
			[],
			[],
			'{"indexSlug":"frontend"}',
		));

		self::assertSame(200, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertTrue($payload['ok']);
		self::assertSame(['frontend'], $payload['queuedIndexes']);
	}

	public function testRequiresKeyReentryWhenChangingProviderOrEndpointWithStoredSecretAndEnforcesSudoAttributes(): void
	{
		$user = $this->createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([UserRoleEnum::from('ROLE_SUPER_ADMIN')]);

		[
			'controller' => $controller,
			'app' => $app,
			'secretsApi' => $secretsApi,
		] = $this->createControllerBundle(
			$user,
			pluginActive: true,
			bus: $this->createStub(MessageBusInterface::class),
			envApiKey: 'sk-existing',
		);

		$secretsApi->set($app, SemanticSearchConfig::API_KEY_SECRET_PROPERTY, 'sk-existing');

		$response = $controller->updateConfig(Request::create(
			'/api/admin/plugins/iikiti-semantic-search/config',
			'PUT',
			[],
			[],
			[],
			[],
			json_encode([
				'provider' => 'openai',
				'endpoint' => 'https://1.1.1.1/v1',
				'model' => 'text-embedding-3-small',
				'dimensions' => 1536,
			], JSON_THROW_ON_ERROR),
		));

		self::assertSame(400, $response->getStatusCode());
		$payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertStringContainsString('clearApiKey', (string) ($payload['error'] ?? ''));

		$unknownSlugResponse = $controller->triggerBackfill(Request::create(
			'/api/admin/plugins/iikiti-semantic-search/backfill',
			'POST',
			[],
			[],
			[],
			[],
			'{"indexSlug":"does_not_exist"}',
		));
		self::assertSame(400, $unknownSlugResponse->getStatusCode());

		foreach (['updateConfig', 'testConnection', 'triggerBackfill'] as $methodName) {
			$attrs = (new \ReflectionMethod(SemanticSearchAdminController::class, $methodName))
				->getAttributes(\Symfony\Component\Security\Http\Attribute\IsGranted::class);
			self::assertNotEmpty($attrs, sprintf('Expected #[IsGranted] on %s', $methodName));
			self::assertSame('IS_AUTHENTICATED_RECENTLY', $attrs[0]->newInstance()->attribute);
		}
	}

	public function testRequiresKeyReentryWhenChangingEndpointOrProviderWithEnvApiKey(): void
	{
		$user = $this->createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([UserRoleEnum::from('ROLE_SUPER_ADMIN')]);

		['controller' => $controller] = $this->createControllerBundle(
			$user,
			pluginActive: true,
			envApiKey: 'sk-env-secret',
		);

		$endpointSwap = $controller->updateConfig(Request::create(
			'/api/admin/plugins/iikiti-semantic-search/config',
			'PUT',
			[],
			[],
			[],
			[],
			json_encode([
				'provider' => 'openai',
				'endpoint' => 'https://1.1.1.1/v1',
				'model' => 'text-embedding-3-small',
				'dimensions' => 1536,
			], JSON_THROW_ON_ERROR),
		));
		self::assertSame(400, $endpointSwap->getStatusCode());

		$providerSwap = $controller->updateConfig(Request::create(
			'/api/admin/plugins/iikiti-semantic-search/config',
			'PUT',
			[],
			[],
			[],
			[],
			json_encode([
				'provider' => 'gemini',
				'model' => 'gemini-embedding-001',
				'dimensions' => 768,
			], JSON_THROW_ON_ERROR),
		));
		self::assertSame(400, $providerSwap->getStatusCode());

		// Switching to keyless Ollama is allowed and detaches the env key.
		$ollamaSwitch = $controller->updateConfig(Request::create(
			'/api/admin/plugins/iikiti-semantic-search/config',
			'PUT',
			[],
			[],
			[],
			[],
			json_encode([
				'provider' => 'ollama',
				'endpoint' => 'https://1.1.1.1/v1',
				'model' => 'nomic-embed-text',
				'dimensions' => 768,
			], JSON_THROW_ON_ERROR),
		));
		self::assertSame(200, $ollamaSwitch->getStatusCode());
		$payload = json_decode((string) $ollamaSwitch->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('none', $payload['config']['apiKeySource']);
		self::assertFalse($payload['config']['hasApiKey']);
	}

	/**
	 * @return array{controller:SemanticSearchAdminController,app:Application,secretsApi:SecretsApi}
	 */
	private function createControllerBundle(
		User $user,
		bool $pluginActive,
		?AuditRecorder $audit = null,
		?MessageBusInterface $bus = null,
		string $envApiKey = '',
	): array {
		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('quote')->willReturnCallback(static fn (mixed $v): string => "'".(string) $v."'");
		$connection->method('fetchAssociative')->willReturn(['default_version' => '0.8.0', 'installed_version' => '0.8.0']);
		$connection->method('fetchOne')->willReturn(1);

		$storedKeys = [];
		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);
		$em->method('persist')->willReturnCallback(static function (object $entity) use (&$storedKeys): void {
			if ($entity instanceof SecretSiteKey) {
				$storedKeys[$entity->getScopeKey()] = $entity;
			}
		});
		$em->method('find')->willReturnCallback(static function (string $className, mixed $id) use (&$storedKeys): mixed {
			return SecretSiteKey::class === $className && is_string($id) ? ($storedKeys[$id] ?? null) : null;
		});

		$secretsApi = new SecretsApi(new SiteMasterKeyManager(
			$em,
			new SecretsKeyring(['k1' => base64_encode(str_repeat('a', 32))], 'k1'),
		));

		$app = new Application();
		(new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id'))->setValue($app, 1);
		$app->setSiteId(0);
		$config = new Configuration([]);
		if ($pluginActive) {
			$config->enablePlugin(SemanticSearchConfig::PLUGIN_SLUG);
		}
		$app->setConfiguration($config);

		$appRepo = $this->createStub(ApplicationRepository::class);
		$appRepo->method('findOneBy')->willReturn($app);

		$registry = new PluginRegistry();
		$registry->add(new PluginManifest(
			'Semantic Search',
			SemanticSearchConfig::PLUGIN_SLUG,
			'iikiti\\Extension\\SemanticSearch',
			'iikiti\\Extension\\SemanticSearch\\SemanticSearchBundle',
			'1.0.0',
			'>=1.0.0',
			activationMode: PluginManifest::ACTIVATION_OPT_IN,
			scope: PluginManifest::SCOPE_APPLICATION,
		));

		$checker = new PluginActivationChecker(
			$registry,
			$this->createStub(SiteRegistry::class),
			$this->createStub(ApplicationRegistry::class),
			$appRepo,
		);

		$tableNames = new DatabaseTableNameResolver($connection, 'cms');
		$sqlHelper = new PostgreSQLSearchSqlHelper();
		$schemaManager = new VectorSchemaManager($em, $tableNames, $sqlHelper);

		$resolver = new SemanticSearchConfigResolver(
			$this->createStub(ApplicationRegistry::class),
			$appRepo,
			$secretsApi,
			'openai',
			'',
			'text-embedding-3-small',
			1536,
			$envApiKey,
		);

		$frontendIndex = new SearchIndex('frontend', 'Frontend');
		$indexRepo = $this->createStub(SearchIndexRepository::class);
		$indexRepo->method('findBy')->willReturn([$frontendIndex]);
		$indexRepo->method('findBySlug')->willReturnCallback(static fn (string $slug): ?SearchIndex => 'frontend' === $slug ? $frontendIndex : null);

		$authChecker = $this->createStub(AuthorizationCheckerInterface::class);
		$authChecker->method('isGranted')->willReturn(true);
		$tokenStorage = $this->createStub(TokenStorageInterface::class);
		$token = $this->createStub(TokenInterface::class);
		$token->method('getUser')->willReturn($user);
		$tokenStorage->method('getToken')->willReturn($token);

		$container = $this->createStub(ContainerInterface::class);
		$container->method('has')->willReturnCallback(static fn (string $id): bool => in_array($id, ['security.authorization_checker', 'security.token_storage'], true));
		$container->method('get')->willReturnCallback(static fn (string $id): mixed => match ($id) {
			'security.authorization_checker' => $authChecker,
			'security.token_storage' => $tokenStorage,
			default => null,
		});

		$mockHttp = new MockHttpClient([new MockResponse('{}')]);
		$controller = new SemanticSearchAdminController(
			$this->createStub(ApplicationRegistry::class),
			$appRepo,
			$em,
			$secretsApi,
			$resolver,
			$schemaManager,
			new EmbeddingProviderRegistry([new OpenAiCompatibleEmbeddingProvider($mockHttp)]),
			$indexRepo,
			new SiteAccessPolicy($this->createStub(SiteRepository::class), new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']])),
			$checker,
			$bus,
			$audit,
		);
		$controller->setContainer($container);

		return [
			'controller' => $controller,
			'app' => $app,
			'secretsApi' => $secretsApi,
		];
	}
}
