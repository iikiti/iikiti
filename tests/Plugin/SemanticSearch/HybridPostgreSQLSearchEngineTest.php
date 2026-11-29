<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchEngine;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderRegistry;
use iikiti\Extension\SemanticSearch\Embedding\QueryEmbeddingCache;
use iikiti\Extension\SemanticSearch\Message\EmbedSearchObject;
use iikiti\Extension\SemanticSearch\Search\HybridPostgreSQLSearchEngine;
use iikiti\Extension\SemanticSearch\Search\HybridSearchExecutor;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class HybridPostgreSQLSearchEngineTest extends TestCase
{
	public function testSkipsDispatchingEmbeddingsWhenPluginInactive(): void
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('createQueryBuilder')->willReturnCallback(
			static fn (): \Doctrine\DBAL\Query\QueryBuilder => new \Doctrine\DBAL\Query\QueryBuilder($connection),
		);
		$connection->method('fetchAssociative')->willReturn(false);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$bus = $this->createMock(MessageBusInterface::class);
		$bus->expects(self::never())->method('dispatch');

		$engine = $this->createEngine($em, $connection, $bus, active: false);
		$page = new Page();
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($page, 10);
		(new \ReflectionProperty(DbObject::class, 'type'))->setValue($page, 'Page');

		$engine->reindexObject(new SearchIndex('frontend', 'Frontend'), $page);
	}

	public function testDispatchesEmbedMessageWhenActiveConfiguredAndSchemaReady(): void
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('createQueryBuilder')->willReturnCallback(
			static fn (): \Doctrine\DBAL\Query\QueryBuilder => new \Doctrine\DBAL\Query\QueryBuilder($connection),
		);
		$connection->method('fetchAssociative')->willReturnCallback(static function (string $sql): array {
			if (str_contains($sql, 'pg_available_extensions')) {
				return ['default_version' => '0.8.0', 'installed_version' => '0.8.0'];
			}

			return ['object_type' => 'Page', 'object_id' => 10, 'search_vector' => "'refund':1", 'data' => '{}'];
		});
		$connection->method('fetchOne')->willReturn(1);

		$metadata = $this->createStub(ClassMetadata::class);
		$metadata->discriminatorValue = 'Page';

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);
		$em->method('getClassMetadata')->willReturn($metadata);

		$bus = $this->createMock(MessageBusInterface::class);
		$bus->expects(self::once())->method('dispatch')->with(
			self::callback(static fn (object $msg): bool => $msg instanceof EmbedSearchObject
				&& 'frontend' === $msg->indexSlug
				&& 'page' === $msg->objectType
				&& 10 === $msg->objectId),
		)->willReturn(new Envelope(new \stdClass()));

		$engine = $this->createEngine($em, $connection, $bus, active: true);
		$page = new Page();
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($page, 10);

		$engine->reindexObject(new SearchIndex('frontend', 'Frontend'), $page);
	}

	private function createEngine(
		EntityManagerInterface $em,
		Connection $connection,
		MessageBusInterface $bus,
		bool $active,
	): HybridPostgreSQLSearchEngine {
		$tableNames = new DatabaseTableNameResolver($connection, 'cms_schema');
		$sqlHelper = new PostgreSQLSearchSqlHelper();
		$lexical = new PostgreSQLSearchEngine($em, 'cms_schema', $sqlHelper);
		$schemaManager = new VectorSchemaManager($em, $tableNames, $sqlHelper);

		$app = new Application();
		$config = new Configuration([]);
		if ($active) {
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

		$executor = new HybridSearchExecutor(
			$em,
			$lexical,
			$resolver,
			$checker,
			$schemaManager,
			new QueryEmbeddingCache(new EmbeddingProviderRegistry([])),
			$tableNames,
			$sqlHelper,
		);

		return new HybridPostgreSQLSearchEngine($lexical, $executor, $schemaManager, $resolver, $checker, $bus);
	}
}
