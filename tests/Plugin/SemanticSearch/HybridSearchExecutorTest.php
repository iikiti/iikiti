<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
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
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Event\SearchEvent;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchEngine;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderRegistry;
use iikiti\Extension\SemanticSearch\Embedding\OpenAiCompatibleEmbeddingProvider;
use iikiti\Extension\SemanticSearch\Embedding\QueryEmbeddingCache;
use iikiti\Extension\SemanticSearch\EventSubscriber\HybridSearchSubscriber;
use iikiti\Extension\SemanticSearch\Search\HybridPostgreSQLSearchEngine;
use iikiti\Extension\SemanticSearch\Search\HybridSearchExecutor;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HybridSearchExecutorTest extends TestCase
{
	public function testDegradesGracefullyWhenPgvectorNotInstalled(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('fetchAssociative')->willReturn(false);
		$connection->method('fetchOne')->willReturn(false);

		$lexicalResult = $this->createStub(Result::class);
		$lexicalResult->method('fetchAllAssociative')->willReturn([
			[
				'object_type' => 'Page',
				'object_id' => 11,
				'data' => '{"title":"Refund Policy"}',
				'rank' => 0.65,
				'total_count' => 1,
				'headline' => '<b>Refund</b> Policy',
			],
		]);
		$connection->expects(self::once())->method('executeQuery')->willReturn($lexicalResult);

		$executor = $this->buildExecutor($connection, active: true);
		$result = $executor->search(new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend), new SearchParams(mode: SearchParams::MODE_HYBRID), 'refund policy');

		self::assertTrue($result->degraded);
		self::assertSame(SearchParams::MODE_LEXICAL, $result->mode);
		self::assertStringContainsString('pgvector', (string) $result->degradedReason);
		self::assertCount(1, $result->hits);
		self::assertSame(11, $result->hits[0]->id);
	}

	public function testExecutesRrfCteWithHalfvecAndSecurityPredicatesOnBothBranches(): void
	{
		$statements = [];
		$capturedSql = '';
		$capturedParams = [];

		$connection = $this->createMock(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('quote')->willReturnCallback(static fn (mixed $v): string => "'".(string) $v."'");
		$connection->method('isTransactionActive')->willReturn(false);
		$connection->method('fetchAssociative')->willReturn([
			'default_version' => '0.8.0',
			'installed_version' => '0.8.0',
		]);
		$connection->method('fetchOne')->willReturn(1);
		$connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
			$statements[] = $sql;

			return 0;
		});

		$rrfResult = $this->createStub(Result::class);
		$rrfResult->method('fetchAllAssociative')->willReturn([
			[
				'object_type' => 'UploadedDigitalAsset',
				'object_id' => 55,
				'data' => '{"title":"Team Retreat"}',
				'rrf_score' => 0.032787,
				'lex_score' => 0.4,
				'lex_rank' => 1,
				'sem_score' => 0.91,
				'sem_rank' => 1,
				'total_count' => 1,
				'headline' => '',
			],
		]);

		$connection->expects(self::once())->method('executeQuery')->willReturnCallback(
			static function (string $sql, array $params) use (&$capturedSql, &$capturedParams, $rrfResult): Result {
				$capturedSql = $sql;
				$capturedParams = $params;

				return $rrfResult;
			},
		);

		$executor = $this->buildExecutor($connection, active: true, dimensions: 3072);
		$index = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		$params = (new SearchParams(mode: SearchParams::MODE_HYBRID, includeScoreDetails: true))
			->withAssetAccess(7, false, false, ['page', 'uploadeddigitalasset']);

		$result = $executor->search($index, $params, 'team retreat outdoor photos');

		self::assertFalse($result->degraded);
		self::assertSame(SearchParams::MODE_HYBRID, $result->mode);
		self::assertCount(1, $result->hits);
		self::assertSame(0.91, $result->hits[0]->data['_scores']['semanticScore']);
		self::assertContains('SET LOCAL hnsw.ef_search = 320', $statements);
		self::assertContains('SET LOCAL hnsw.iterative_scan = relaxed_order', $statements);
		self::assertStringContainsString('embedding::halfvec(3072) <=> CAST(:query_vector AS halfvec(3072))', $capturedSql);
		self::assertStringContainsString('INNER JOIN cms_schema.search_frontend indexed ON lower(indexed.object_type) = lower(emb.object_type)', $capturedSql);
		self::assertStringContainsString('HAVING MIN(sc.distance) <= CAST(:max_distance AS double precision)', $capturedSql);
		self::assertStringContainsString('ORDER BY rrf_score DESC, COALESCE(l.object_id, s.object_id) ASC', $capturedSql);
		self::assertSame(2, substr_count($capturedSql, 'digital_asset_site_grants'));
		self::assertSame(2, substr_count($capturedSql, "asset_expiry_action = 'make_private'"));
		self::assertSame(7, $capturedParams['asset_site_id']);
		self::assertSqlParameterParity($capturedSql, $capturedParams);
	}

	public function testSemanticModeBindsQueryOnlyWhenHeadlineUsesTsQueryAndMaintainsSqlParameterParity(): void
	{
		// 1. highlight: false — :query must NOT be bound
		[$connNoHl, $sqlNoHl, $paramsNoHl] = $this->executeSemanticScenario(
			highlight: false,
			includeTitleField: true,
			headlineRaw: '',
		);
		self::assertArrayNotHasKey('query', $paramsNoHl);
		self::assertSqlParameterParity($sqlNoHl, $paramsNoHl);

		// 2. highlight: true with no display fields ("'' AS headline") — :query must NOT be bound
		[, $sqlDefaultOnly, $paramsDefaultOnly] = $this->executeSemanticScenario(
			highlight: true,
			includeTitleField: false,
			headlineRaw: '',
		);
		self::assertArrayNotHasKey('query', $paramsDefaultOnly);
		self::assertSqlParameterParity($sqlDefaultOnly, $paramsDefaultOnly);

		// 3. highlight: true with display field — :query IS bound and sentinels format to <mark>
		[$resultWithHl, $sqlWithHl, $paramsWithHl] = $this->executeSemanticScenario(
			highlight: true,
			includeTitleField: true,
			headlineRaw: PostgreSQLSearchSqlHelper::HEADLINE_START_SENTINEL.'Retreat'.PostgreSQLSearchSqlHelper::HEADLINE_END_SENTINEL.' <script>alert(1)</script>',
		);
		self::assertSame('team retreat', $paramsWithHl['query'] ?? null);
		self::assertSqlParameterParity($sqlWithHl, $paramsWithHl);
		self::assertCount(1, $resultWithHl->hits);
		self::assertSame('<mark>Retreat</mark> &lt;script&gt;alert(1)&lt;/script&gt;', $resultWithHl->hits[0]->highlights['snippet'] ?? null);
	}

	public function testSemanticModeReturnsEmptyResultWhenIndexTableIsMissing(): void
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('quote')->willReturnCallback(static fn (mixed $v): string => "'".(string) $v."'");
		$connection->method('isTransactionActive')->willReturn(false);
		$connection->method('fetchAssociative')->willReturn(['default_version' => '0.8.0', 'installed_version' => '0.8.0']);
		$connection->method('fetchOne')->willReturn(1);
		$connection->method('executeQuery')->willThrowException(
			new \Doctrine\DBAL\Exception\TableNotFoundException(
				new \Doctrine\DBAL\Driver\PDO\Exception('relation "cms_schema.search_frontend" does not exist'),
				null,
			),
		);

		$executor = $this->buildExecutor($connection, active: true, dimensions: 64);
		$index = new \iikiti\CMS\Search\Entity\SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		$result = $executor->search($index, new SearchParams(mode: SearchParams::MODE_SEMANTIC, highlight: false), 'team retreat');

		self::assertFalse($result->degraded);
		self::assertSame(0, $result->total);
		self::assertSame([], $result->hits);
	}

	/**
	 * @return array{0:\iikiti\CMS\Search\Service\SearchResult,1:string,2:array<string,mixed>}
	 */
	private function executeSemanticScenario(bool $highlight, bool $includeTitleField, string $headlineRaw): array
	{
		$capturedSql = '';
		$capturedParams = [];

		$connection = $this->createMock(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('quote')->willReturnCallback(static fn (mixed $v): string => "'".(string) $v."'");
		$connection->method('isTransactionActive')->willReturn(false);
		$connection->method('fetchAssociative')->willReturn(['default_version' => '0.8.0', 'installed_version' => '0.8.0']);
		$connection->method('fetchOne')->willReturn(1);
		$connection->method('executeStatement')->willReturn(0);

		$row = [
			'object_type' => 'page',
			'object_id' => 9,
			'data' => '{"title":"Team Retreat"}',
			'rrf_score' => 0.89,
			'lex_score' => null,
			'lex_rank' => null,
			'sem_score' => 0.89,
			'sem_rank' => 1,
			'total_count' => 1,
		];
		if ($highlight) {
			$row['headline'] = $headlineRaw;
		}
		$dbResult = $this->createStub(Result::class);
		$dbResult->method('fetchAllAssociative')->willReturn([$row]);

		$connection->expects(self::once())->method('executeQuery')->willReturnCallback(
			static function (string $sql, array $params) use (&$capturedSql, &$capturedParams, $dbResult): Result {
				$capturedSql = $sql;
				$capturedParams = $params;

				return $dbResult;
			},
		);

		$executor = $this->buildExecutor($connection, active: true, dimensions: 64);
		$index = new \iikiti\CMS\Search\Entity\SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		if ($includeTitleField) {
			$index->addField(new \iikiti\CMS\Search\Entity\SearchIndexField(
				'title',
				\iikiti\CMS\Search\Enum\SearchFieldSourceType::Property,
				'title',
			));
		}

		$result = $executor->search($index, new SearchParams(mode: SearchParams::MODE_SEMANTIC, highlight: $highlight), 'team retreat');

		return [$result, $capturedSql, $capturedParams];
	}

	/**
	 * @param array<string,mixed> $boundParams
	 */
	private static function assertSqlParameterParity(string $sql, array $boundParams): void
	{
		// Strip PostgreSQL type casts (::type) and single-quoted string literals before scanning :param placeholders.
		$stripped = (string) preg_replace("/'(?:''|[^'])*'/", "''", $sql);
		$stripped = (string) preg_replace('/::[a-zA-Z_][a-zA-Z0-9_]*/', '', $stripped);
		preg_match_all('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)/', $stripped, $matches);
		$sqlPlaceholders = array_values(array_unique($matches[1]));
		$boundKeys = array_keys($boundParams);

		sort($sqlPlaceholders);
		sort($boundKeys);

		self::assertSame($sqlPlaceholders, $boundKeys, 'SQL named placeholders must exactly match bound parameters.');
	}

	public function testDegradesSafelyInsideActiveTransactionUsingSavepoint(): void
	{
		$savepoints = [];
		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('quote')->willReturnCallback(static fn (mixed $v): string => "'".(string) $v."'");
		$connection->method('isTransactionActive')->willReturn(true);
		$connection->method('fetchAssociative')->willReturn([
			'default_version' => '0.8.0',
			'installed_version' => '0.8.0',
		]);
		$connection->method('fetchOne')->willReturn(1);
		$connection->method('createSavepoint')->willReturnCallback(static function (string $name) use (&$savepoints): void {
			$savepoints[] = 'create:'.$name;
		});
		$connection->method('releaseSavepoint')->willReturnCallback(static function (string $name) use (&$savepoints): void {
			$savepoints[] = 'release:'.$name;
		});
		$connection->method('rollbackSavepoint')->willReturnCallback(static function (string $name) use (&$savepoints): void {
			$savepoints[] = 'rollback:'.$name;
		});

		$lexicalResult = $this->createStub(Result::class);
		$lexicalResult->method('fetchAllAssociative')->willReturn([
			[
				'object_type' => 'page',
				'object_id' => 21,
				'data' => '{"title":"Graceful Fallback"}',
				'rank' => 0.5,
				'total_count' => 1,
				'headline' => '',
			],
		]);

		$queryCalls = 0;
		$connection->method('executeQuery')->willReturnCallback(
			static function (string $sql) use (&$queryCalls, $lexicalResult): Result {
				++$queryCalls;
				if (1 === $queryCalls) {
					throw new \RuntimeException('simulated vector failure');
				}

				return $lexicalResult;
			},
		);

		$executor = $this->buildExecutor($connection, active: true, dimensions: 64);
		$result = $executor->search(new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend), new SearchParams(mode: SearchParams::MODE_HYBRID), 'fallback');

		self::assertTrue($result->degraded);
		self::assertSame(SearchParams::MODE_LEXICAL, $result->mode);
		self::assertSame('Vector query failed.', $result->degradedReason);
		self::assertCount(1, $result->hits);
		self::assertContains('create:iikiti_hybrid_search_sp', $savepoints);
		self::assertContains('rollback:iikiti_hybrid_search_sp', $savepoints);
	}

	public function testSubscriberHandlesOptedInPostgresqlAdminIndexWithoutTouchingHybridEngine(): void
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('fetchAssociative')->willReturn(false);
		$connection->method('fetchOne')->willReturn(false);
		$lexicalResult = $this->createStub(Result::class);
		$lexicalResult->method('fetchAllAssociative')->willReturn([]);
		$connection->method('executeQuery')->willReturn($lexicalResult);

		[$executor, $resolver, $checker, $schemaManager] = $this->buildComponents($connection, active: true);
		$subscriber = new HybridSearchSubscriber($executor, $resolver, $checker, $schemaManager);

		$adminIndex = new SearchIndex('admin', 'Admin', SearchIndexType::Admin, 'postgresql');
		$event = new SearchEvent($adminIndex, 'retreat', new SearchParams());
		$subscriber->onSearch($event);

		self::assertTrue($event->isHandled());
		self::assertTrue($event->getResult()->degraded);

		// Already postgresql_hybrid engine should not be intercepted twice by subscriber
		$hybridIndex = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend, HybridPostgreSQLSearchEngine::ENGINE_NAME);
		$hybridEvent = new SearchEvent($hybridIndex, 'retreat', new SearchParams());
		$subscriber->onSearch($hybridEvent);

		self::assertFalse($hybridEvent->isHandled());
	}

	private function buildExecutor(Connection $connection, bool $active, int $dimensions = 64): HybridSearchExecutor
	{
		[$executor] = $this->buildComponents($connection, $active, $dimensions);

		return $executor;
	}

	/**
	 * @return array{0:HybridSearchExecutor,1:SemanticSearchConfigResolver,2:PluginActivationChecker,3:VectorSchemaManager}
	 */
	private function buildComponents(Connection $connection, bool $active, int $dimensions = 64): array
	{
		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$tableNames = new DatabaseTableNameResolver($connection, 'cms_schema');
		$sqlHelper = new PostgreSQLSearchSqlHelper();
		$lexicalEngine = new PostgreSQLSearchEngine($em, 'cms_schema', $sqlHelper);

		$app = new Application();
		$appConfig = new Configuration([
			'plugins' => [
				'configuration' => [
					SemanticSearchConfig::PLUGIN_SLUG => [
						'provider' => 'openai',
						'dimensions' => $dimensions,
						'hybridIndexSlugs' => ['frontend', 'admin'],
					],
				],
			],
		]);
		if ($active) {
			$appConfig->enablePlugin(SemanticSearchConfig::PLUGIN_SLUG);
		}
		$app->setConfiguration($appConfig);

		$appRepo = $this->createStub(ApplicationRepository::class);
		$appRepo->method('findOneBy')->willReturn($app);

		$pluginRegistry = new PluginRegistry();
		$pluginRegistry->add(new PluginManifest(
			'Semantic Search',
			SemanticSearchConfig::PLUGIN_SLUG,
			'iikiti\\Extension\\SemanticSearch',
			'iikiti\\Extension\\SemanticSearch\\SemanticSearchBundle',
			'1.0.0',
			'>=1.0.0',
			activationMode: PluginManifest::ACTIVATION_OPT_IN,
			scope: PluginManifest::SCOPE_APPLICATION,
		));

		$activationChecker = new PluginActivationChecker(
			$pluginRegistry,
			$this->createStub(SiteRegistry::class),
			$this->createStub(ApplicationRegistry::class),
			$appRepo,
		);

		$configResolver = new SemanticSearchConfigResolver(
			$this->createStub(ApplicationRegistry::class),
			$appRepo,
			null,
			'openai',
			'',
			'text-embedding-3-small',
			$dimensions,
			'sk-test-key',
		);

		$schemaManager = new VectorSchemaManager($em, $tableNames, $sqlHelper);

		$mockHttp = new MockHttpClient([
			new MockResponse(json_encode([
				'data' => [['index' => 0, 'embedding' => array_fill(0, $dimensions, 0.25)]],
			], JSON_THROW_ON_ERROR)),
		]);
		$queryCache = new QueryEmbeddingCache(
			new EmbeddingProviderRegistry([new OpenAiCompatibleEmbeddingProvider($mockHttp)]),
		);

		$executor = new HybridSearchExecutor(
			$em,
			$lexicalEngine,
			$configResolver,
			$activationChecker,
			$schemaManager,
			$queryCache,
			$tableNames,
			$sqlHelper,
		);

		return [$executor, $configResolver, $activationChecker, $schemaManager];
	}
}
