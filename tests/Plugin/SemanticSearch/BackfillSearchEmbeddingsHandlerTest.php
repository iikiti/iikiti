<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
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
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\SemanticSearch\Message\BackfillSearchEmbeddings;
use iikiti\Extension\SemanticSearch\Message\EmbedSearchObject;
use iikiti\Extension\SemanticSearch\MessageHandler\BackfillSearchEmbeddingsHandler;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class BackfillSearchEmbeddingsHandlerTest extends TestCase
{
	public function testDispatchesEmbedMessagesAndChainsNextKeysetPage(): void
	{
		$capturedSql = '';
		$capturedParams = [];
		$capturedTypes = [];

		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('fetchAssociative')->willReturn(['default_version' => '0.8.0', 'installed_version' => '0.8.0']);
		$connection->method('fetchOne')->willReturn(1);
		$connection->method('fetchAllAssociative')->willReturnCallback(
			static function (string $sql, array $params, array $types) use (&$capturedSql, &$capturedParams, &$capturedTypes): array {
				$capturedSql = $sql;
				$capturedParams = $params;
				$capturedTypes = $types;

				return [
					['object_type' => 'Page', 'object_id' => 10],
					['object_type' => 'UploadedDigitalAsset', 'object_id' => 25],
				];
			},
		);

		$dispatched = [];
		$handler = $this->createHandler($connection, $dispatched);
		$handler(new BackfillSearchEmbeddings('frontend', lastObjectId: 0, batchSize: 2));

		self::assertStringContainsString('(object_type, object_id) > (:last_type, :last_id)', $capturedSql);
		self::assertSame(['last_type' => '', 'last_id' => 0, 'limit' => 2], $capturedParams);
		self::assertSame([
			'last_type' => ParameterType::STRING,
			'last_id' => ParameterType::INTEGER,
			'limit' => ParameterType::INTEGER,
		], $capturedTypes);

		self::assertCount(3, $dispatched);
		self::assertInstanceOf(EmbedSearchObject::class, $dispatched[0]);
		self::assertInstanceOf(EmbedSearchObject::class, $dispatched[1]);
		self::assertInstanceOf(BackfillSearchEmbeddings::class, $dispatched[2]);
		self::assertSame(25, $dispatched[2]->lastObjectId);
		self::assertSame('UploadedDigitalAsset', $dispatched[2]->lastObjectType);
	}

	public function testStopsAtPartialFinalPageAndIgnoresMissingSearchTable(): void
	{
		$partialConnection = $this->createStub(Connection::class);
		$partialConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$partialConnection->method('fetchAssociative')->willReturn(['default_version' => '0.8.0', 'installed_version' => '0.8.0']);
		$partialConnection->method('fetchOne')->willReturn(1);
		$partialConnection->method('fetchAllAssociative')->willReturn([
			['object_type' => 'Page', 'object_id' => 10],
		]);

		$dispatched = [];
		$handler = $this->createHandler($partialConnection, $dispatched);
		$handler(new BackfillSearchEmbeddings('frontend', lastObjectId: 0, batchSize: 5));

		self::assertCount(1, $dispatched);
		self::assertInstanceOf(EmbedSearchObject::class, $dispatched[0]);

		$missingTableConnection = $this->createStub(Connection::class);
		$missingTableConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$missingTableConnection->method('fetchAssociative')->willReturn(['default_version' => '0.8.0', 'installed_version' => '0.8.0']);
		$missingTableConnection->method('fetchOne')->willReturn(1);
		$missingTableConnection->method('fetchAllAssociative')->willThrowException(
			new TableNotFoundException(new PdoDriverException('relation "cms.search_frontend" does not exist'), null),
		);

		$missingDispatched = [];
		$missingHandler = $this->createHandler($missingTableConnection, $missingDispatched);
		$missingHandler(new BackfillSearchEmbeddings('frontend', lastObjectId: 0, batchSize: 5));

		self::assertCount(0, $missingDispatched);
	}

	/**
	 * @param list<object> $dispatched
	 */
	private function createHandler(Connection $connection, array &$dispatched): BackfillSearchEmbeddingsHandler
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

		$bus = $this->createStub(MessageBusInterface::class);
		$bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
			$dispatched[] = $message;

			return new Envelope($message);
		});

		return new BackfillSearchEmbeddingsHandler($em, $tableNames, $resolver, $checker, $schemaManager, $bus, $sqlHelper);
	}
}
