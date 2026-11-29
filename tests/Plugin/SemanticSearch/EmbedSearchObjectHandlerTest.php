<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Entity\SearchIndexField;
use iikiti\CMS\Search\Enum\SearchFieldSourceType;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderRegistry;
use iikiti\Extension\SemanticSearch\Embedding\OpenAiCompatibleEmbeddingProvider;
use iikiti\Extension\SemanticSearch\Indexing\SearchDocumentExtractor;
use iikiti\Extension\SemanticSearch\Indexing\TextChunker;
use iikiti\Extension\SemanticSearch\Message\EmbedSearchObject;
use iikiti\Extension\SemanticSearch\MessageHandler\EmbedSearchObjectHandler;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EmbedSearchObjectHandlerTest extends TestCase
{
	public function testSkipsProviderCallWhenContentHashMatches(): void
	{
		$chunker = new TextChunker();
		$config = new SemanticSearchConfig(dimensions: 64, apiKey: 'sk-test');
		$expectedHash = $chunker->computeContentHash('Refund Policy', $config);

		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('fetchOne')->willReturn(1);
		$connection->method('fetchAssociative')->willReturnCallback(static function (string $sql) use ($expectedHash): array|false {
			if (str_contains($sql, 'pg_available_extensions')) {
				return ['default_version' => '0.8.0', 'installed_version' => '0.8.0'];
			}
			if (str_contains($sql, 'object_lookup')) {
				return ['id' => 12, 'type' => 'Page'];
			}
			if (str_contains($sql, 'search_embeddings')) {
				return ['content_hash' => $expectedHash, 'cnt' => 1];
			}

			return false;
		});
		$connection->method('fetchAllAssociative')->willReturn([
			['name' => 'title', 'value' => json_encode('Refund Policy')],
		]);

		$httpCalls = 0;
		$mockHttp = new MockHttpClient(static function () use (&$httpCalls): MockResponse {
			++$httpCalls;

			return new MockResponse('{}');
		});

		$handler = $this->createHandler($connection, $mockHttp);
		$handler(new EmbedSearchObject('frontend', 'Page', 12));

		self::assertSame(0, $httpCalls);
	}

	public function testUpsertsChunksAndDeletesStaleChunksWhenChanged(): void
	{
		$statements = [];
		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('fetchOne')->willReturn(1);
		$connection->method('fetchAssociative')->willReturnCallback(static function (string $sql): array|false {
			if (str_contains($sql, 'pg_available_extensions')) {
				return ['default_version' => '0.8.0', 'installed_version' => '0.8.0'];
			}
			if (str_contains($sql, 'object_lookup')) {
				return ['id' => 12, 'type' => 'Page'];
			}

			return false;
		});
		$connection->method('fetchAllAssociative')->willReturn([
			['name' => 'title', 'value' => json_encode('Updated Refund Policy')],
		]);
		$connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $params = []) use (&$statements): int {
			$statements[] = ['sql' => $sql, 'params' => $params];

			return 1;
		});

		$mockHttp = new MockHttpClient([
			new MockResponse(json_encode([
				'data' => [['index' => 0, 'embedding' => array_fill(0, 64, 0.3)]],
			], JSON_THROW_ON_ERROR)),
		]);

		$handler = $this->createHandler($connection, $mockHttp);
		$handler(new EmbedSearchObject('frontend', 'Page', 12));

		self::assertCount(2, $statements);
		self::assertStringContainsString('INSERT INTO cms.search_embeddings', $statements[0]['sql']);
		self::assertSame(12, $statements[0]['params']['id']);
		self::assertStringContainsString('chunk_index >= :max_index', $statements[1]['sql']);
		self::assertSame(1, $statements[1]['params']['max_index']);
		self::assertSame('page', $statements[0]['params']['type']);
	}

	public function testDeletesStaleEmbeddingsForPrivateAssetsAndHandlesRetryableVsPermanentErrors(): void
	{
		$deleted = 0;
		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('fetchOne')->willReturn(1);
		$connection->method('fetchAssociative')->willReturnCallback(static function (string $sql): array|false {
			if (str_contains($sql, 'pg_available_extensions')) {
				return ['default_version' => '0.8.0', 'installed_version' => '0.8.0'];
			}
			if (str_contains($sql, 'object_lookup')) {
				return ['id' => 70, 'type' => 'UploadedDigitalAsset', 'asset_visibility' => 'private'];
			}

			return false;
		});
		$connection->method('fetchAllAssociative')->willReturn([]);
		$connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$deleted): int {
			if (str_contains($sql, 'DELETE FROM')) {
				++$deleted;
			}

			return 1;
		});

		$handler = $this->createHandler($connection, new MockHttpClient([new MockResponse('{}')]));
		self::assertSame('deleted', $handler->process(new EmbedSearchObject('frontend', 'UploadedDigitalAsset', 70)));
		self::assertSame(1, $deleted);

		// Permanent 400 HTTP error returns skipped cleanly
		$pageConn = $this->createStub(Connection::class);
		$pageConn->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$pageConn->method('fetchOne')->willReturn(1);
		$pageConn->method('fetchAssociative')->willReturnCallback(static function (string $sql): array|false {
			if (str_contains($sql, 'pg_available_extensions')) {
				return ['default_version' => '0.8.0', 'installed_version' => '0.8.0'];
			}
			if (str_contains($sql, 'object_lookup')) {
				return ['id' => 12, 'type' => 'Page'];
			}

			return false;
		});
		$pageConn->method('fetchAllAssociative')->willReturn([['name' => 'title', 'value' => json_encode('Hello')]]);

		$permanentHandler = $this->createHandler($pageConn, new MockHttpClient([new MockResponse('{}', ['http_code' => 400])]));
		self::assertSame('skipped', $permanentHandler->process(new EmbedSearchObject('frontend', 'Page', 12)));

		// Retryable 500 error rethrows for Messenger retry
		$retryableHandler = $this->createHandler($pageConn, new MockHttpClient([new MockResponse('{}', ['http_code' => 500])]));
		$this->expectException(\iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderException::class);
		$retryableHandler->process(new EmbedSearchObject('frontend', 'Page', 12));
	}

	private function createHandler(Connection $connection, MockHttpClient $httpClient): EmbedSearchObjectHandler
	{
		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$tableNames = new DatabaseTableNameResolver($connection, 'cms');
		$sqlHelper = new PostgreSQLSearchSqlHelper();
		$schemaManager = new VectorSchemaManager($em, $tableNames, $sqlHelper);

		$app = new Application();
		$config = new Configuration([]);
		$config->enablePlugin(SemanticSearchConfig::PLUGIN_SLUG);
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
		$resolver = new SemanticSearchConfigResolver(
			$this->createStub(ApplicationRegistry::class),
			$appRepo,
			null,
			'openai',
			'',
			'text-embedding-3-small',
			64,
			'sk-test',
		);

		$index = new SearchIndex('frontend', 'Frontend');
		$index->addField(new SearchIndexField('title', SearchFieldSourceType::Property, 'title'));
		$indexRepo = $this->createStub(SearchIndexRepository::class);
		$indexRepo->method('findBySlug')->willReturn($index);

		return new EmbedSearchObjectHandler(
			$em,
			$indexRepo,
			$resolver,
			$checker,
			$schemaManager,
			new SearchDocumentExtractor($em, $tableNames, $sqlHelper),
			new TextChunker(),
			new EmbeddingProviderRegistry([new OpenAiCompatibleEmbeddingProvider($httpClient)]),
		);
	}
}
