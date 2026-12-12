<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Entity\SearchIndexField;
use iikiti\CMS\Search\Enum\SearchFieldSourceType;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchEngine;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Service\Configuration;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\CMS\Tests\Support\EnablesSearchAutoIndex;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderRegistry;
use iikiti\Extension\SemanticSearch\Embedding\OpenAiCompatibleEmbeddingProvider;
use iikiti\Extension\SemanticSearch\Embedding\QueryEmbeddingCache;
use iikiti\Extension\SemanticSearch\Indexing\SearchDocumentExtractor;
use iikiti\Extension\SemanticSearch\Search\HybridSearchExecutor;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HybridSearchIntegrationTest extends KernelTestCase
{
	use ContainerServiceTrait;
	use EnablesSearchAutoIndex;

	private EntityManagerInterface $entityManager;

	protected function setUp(): void
	{
		self::bootKernel();
		$this->entityManager = self::getService(EntityManagerInterface::class);
		$this->entityManager->getConnection()->beginTransaction();
	}

	protected function tearDown(): void
	{
		if ($this->entityManager->getConnection()->isTransactionActive()) {
			$this->entityManager->getConnection()->rollBack();
		}
		parent::tearDown();
	}

	public function testPostgresqlRebuildAndSecurityIsolationAndGracefulDegradation(): void
	{
		$container = self::getContainer();
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = $container->get(DatabaseTableNameResolver::class);
		/** @var PostgreSQLSearchEngine $engine */
		$engine = $container->get(PostgreSQLSearchEngine::class);
		/** @var HybridSearchExecutor $hybridExecutor */
		$hybridExecutor = $container->get(HybridSearchExecutor::class);

		$now = new \DateTimeImmutable();

		$siteA = new Site();
		$siteA->setSiteId(0);
		$siteA->setCreatorId(0);
		$siteA->setCreatedDate($now);
		$siteA->setProperties(new ArrayCollection());
		$siteA->setProperty('name', 'Site A');
		$this->entityManager->persist($siteA);

		$siteB = new Site();
		$siteB->setSiteId(0);
		$siteB->setCreatorId(0);
		$siteB->setCreatedDate($now);
		$siteB->setProperties(new ArrayCollection());
		$siteB->setProperty('name', 'Site B');
		$this->entityManager->persist($siteB);
		$this->entityManager->flush();

		$pageA = new Page();
		$pageA->setSite($siteA);
		$pageA->setCreatorId(0);
		$pageA->setCreatedDate($now);
		$pageA->setIsPublished(true);
		$pageA->setProperties(new ArrayCollection());
		$pageA->setProperty('title', 'Refund Policy Guide');
		$this->entityManager->persist($pageA);

		$pageB = new Page();
		$pageB->setSite($siteB);
		$pageB->setCreatorId(0);
		$pageB->setCreatedDate($now);
		$pageB->setIsPublished(true);
		$pageB->setProperties(new ArrayCollection());
		$pageB->setProperty('title', 'Refund Policy Secret Site B');
		$this->entityManager->persist($pageB);

		$publicAsset = new UploadedDigitalAsset('Refund Form Public', 'application/pdf', bin2hex(random_bytes(32)));
		$publicAsset->setCreatorId(0);
		$publicAsset->setCreatedDate($now);
		$publicAsset->setVisibility('public');
		$publicAsset->setExtractedText('Refund eligibility within 30 days.');
		$this->entityManager->persist($publicAsset);

		$expiredPrivateAsset = new UploadedDigitalAsset('Refund Form Expired', 'application/pdf', bin2hex(random_bytes(32)));
		$expiredPrivateAsset->setCreatorId(0);
		$expiredPrivateAsset->setCreatedDate($now);
		$expiredPrivateAsset->setVisibility('public');
		$expiredPrivateAsset->setExpiresAt(new \DateTimeImmutable('-1 day'));
		$expiredPrivateAsset->setExpiryAction(UploadedDigitalAsset::EXPIRY_ACTION_MAKE_PRIVATE);
		$expiredPrivateAsset->setExtractedText('Expired refund memo.');
		$this->entityManager->persist($expiredPrivateAsset);
		$this->entityManager->flush();

		$grantsTable = $tableNames->resolve('digital_asset_site_grants');
		$connection = $this->entityManager->getConnection();
		$connection->insert($grantsTable, ['asset_id' => $publicAsset->getId(), 'site_id' => $siteA->getId()]);
		$connection->insert($grantsTable, ['asset_id' => $expiredPrivateAsset->getId(), 'site_id' => $siteA->getId()]);

		$slug = 'it_'.bin2hex(random_bytes(4));
		$frontendIndex = new SearchIndex($slug, 'Integration Frontend', SearchIndexType::Frontend);
		$frontendIndex->addField(new SearchIndexField('title', SearchFieldSourceType::Property, 'title')->setWeight(4));

		$engine->rebuildIndex($frontendIndex);

		$params = new SearchParams(mode: SearchParams::MODE_HYBRID)->
			withAssetAccess($siteA->getId(), false, false, ['page', 'uploadeddigitalasset']);

		// Hybrid executor runs against local PostgreSQL 18.7; degrades cleanly when pgvector is absent.
		$result = $hybridExecutor->search($frontendIndex, $params, 'refund');
		$ids = array_map(static fn ($hit): string => (string) $hit->id, $result->hits);

		self::assertSame(SearchParams::MODE_LEXICAL, $result->mode);
		self::assertTrue($result->degraded);
		self::assertContains((string) $pageA->getId(), $ids);
		self::assertContains((string) $publicAsset->getId(), $ids);
		self::assertNotContains((string) $pageB->getId(), $ids);
		self::assertNotContains((string) $expiredPrivateAsset->getId(), $ids);

		// Verify default-field SearchIndex (only seeded extracted_text) rebuilds cleanly without SQL syntax errors.
		$defaultSlug = 'it_def_'.bin2hex(random_bytes(4));
		$defaultIndex = new SearchIndex($defaultSlug, 'Default Only', SearchIndexType::Custom);
		$engine->rebuildIndex($defaultIndex);

		// Verify speculative query on missing index table inside active transaction uses savepoint and does not abort TX.
		$missing = $engine->search(new SearchIndex('it_missing_'.bin2hex(random_bytes(4)), 'Missing'), $params, 'refund');
		self::assertSame(0, $missing->total);
		self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));

		// Verify SearchDocumentExtractor skips expired/private assets and extracts LocalizedValue/public content cleanly.
		/** @var SearchDocumentExtractor $extractor */
		$extractor = $container->get(SearchDocumentExtractor::class);
		$expiredId = $expiredPrivateAsset->getId();
		$publicId = $publicAsset->getId();
		self::assertNotNull($expiredId);
		self::assertNotNull($publicId);
		self::assertSame('', $extractor->extract($frontendIndex, 'uploadeddigitalasset', $expiredId, allowPrivateAssets: true));
		self::assertStringContainsString('Refund eligibility', $extractor->extract($frontendIndex, 'uploadeddigitalasset', $publicId));

		// Also verify admin-style BIGINT / TIMESTAMP columns rebuild cleanly without COALESCE or deleted_at errors.
		$adminSlug = 'it_adm_'.bin2hex(random_bytes(4));
		$adminIndex = new SearchIndex($adminSlug, 'Integration Admin', SearchIndexType::Admin);
		$adminIndex->addField(new SearchIndexField('id', SearchFieldSourceType::Column, 'id')->setWeight(1));
		$adminIndex->addField(new SearchIndexField('created_date', SearchFieldSourceType::Column, 'created_date')->setWeight(1));
		$adminIndex->addField(new SearchIndexField('title', SearchFieldSourceType::Property, 'title')->setWeight(4));

		$engine->rebuildIndex($adminIndex);
		$adminResult = $engine->search($adminIndex, new SearchParams()->withAssetAccess(null, true, true), 'refund');
		self::assertGreaterThanOrEqual(2, $adminResult->total);
	}

	public function testDoctrineLifecycleSyncsInsertPropertyUpdateAndDeletionWithoutTypeReflection(): void
	{
		$container = self::getContainer();
		/** @var PostgreSQLSearchEngine $engine */
		$engine = $container->get(PostgreSQLSearchEngine::class);

		$now = new \DateTimeImmutable();
		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$site->setProperties(new ArrayCollection());
		$site->setProperty('name', 'Lifecycle Site');
		$this->entityManager->persist($site);
		$this->entityManager->flush();

		$slug = 'it_life_'.bin2hex(random_bytes(4));
		$index = new SearchIndex($slug, 'Lifecycle Locked Admin', SearchIndexType::Admin);
		$index->setSystemLocked(true);
		$index->setEnabled(true);
		$index->addField(new SearchIndexField('title', SearchFieldSourceType::Property, 'title')->setWeight(4));
		$this->entityManager->persist($index);
		$this->entityManager->flush();
		$engine->createIndex($index);

		$page = new Page();
		$page->setSite($site);
		$page->setCreatorId(0);
		$page->setCreatedDate($now);
		$page->setProperties(new ArrayCollection());
		$page->setProperty('title', 'UniqueLifecycleAlpha');
		$this->entityManager->persist($page);
		$this->entityManager->flush();

		$pageId = $page->getId();
		self::assertNotNull($pageId);

		$alphaHits = $engine->search($index, new SearchParams()->withAssetAccess(null, true, true), 'UniqueLifecycleAlpha');
		self::assertSame(1, $alphaHits->total);

		// Update non-secret ObjectProperty and verify SearchIndexListener reindexes it.
		$page->setProperty('title', 'UniqueLifecycleBeta');
		$this->entityManager->flush();
		$betaHits = $engine->search($index, new SearchParams()->withAssetAccess(null, true, true), 'UniqueLifecycleBeta');
		self::assertSame(1, $betaHits->total);

		// Delete entity and verify SearchIndexListener removes it even from system-locked index.
		$this->entityManager->remove($page);
		$this->entityManager->flush();

		$afterDelete = $engine->search($index, new SearchParams()->withAssetAccess(null, true, true), 'UniqueLifecycleBeta');
		self::assertSame(0, $afterDelete->total);
	}

	public function testTrigramAutocompleteEscapesLikeWildcardsAndReindexUsesSavepoint(): void
	{
		$container = self::getContainer();
		/** @var PostgreSQLSearchEngine $engine */
		$engine = $container->get(PostgreSQLSearchEngine::class);

		$now = new \DateTimeImmutable();
		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$site->setProperties(new ArrayCollection());
		$site->setProperty('name', 'Trgm Site');
		$this->entityManager->persist($site);
		$this->entityManager->flush();

		$pagePercent = new Page();
		$pagePercent->setSite($site);
		$pagePercent->setCreatorId(0);
		$pagePercent->setCreatedDate($now);
		$pagePercent->setIsPublished(true);
		$pagePercent->setProperties(new ArrayCollection());
		$pagePercent->setProperty('title', '50% Discount Guide');
		$this->entityManager->persist($pagePercent);

		$pageOther = new Page();
		$pageOther->setSite($site);
		$pageOther->setCreatorId(0);
		$pageOther->setCreatedDate($now);
		$pageOther->setIsPublished(true);
		$pageOther->setProperties(new ArrayCollection());
		$pageOther->setProperty('title', '500 Unrelated Page');
		$this->entityManager->persist($pageOther);
		$this->entityManager->flush();

		$slug = 'it_trgm_'.bin2hex(random_bytes(4));
		$index = new SearchIndex($slug, 'Trigram Autocomplete', SearchIndexType::Custom);
		$index->setOptions(['use_trgm' => true]);
		$index->addField(new SearchIndexField('title', SearchFieldSourceType::Property, 'title')->setWeight(4));

		$engine->createIndex($index);
		$engine->reindexObject($index, $pagePercent);
		$engine->reindexObject($index, $pageOther);

		$params = new SearchParams()->withAssetAccess($site->getId(), false, false);
		$suggestions = $engine->autocomplete($index, '50%', 10, $params);
		$labels = array_column($suggestions, 'label');

		self::assertContains('50% Discount Guide', $labels);
		self::assertNotContains('500 Unrelated Page', $labels);
	}

	public function testPgvectorCapabilityAndConditionalRrfQuery(): void
	{
		$container = self::getContainer();
		/** @var VectorSchemaManager $schemaManager */
		$schemaManager = $container->get(VectorSchemaManager::class);
		$cap = $schemaManager->probeCapability();

		if (!$cap->available) {
			self::markTestSkipped('pgvector extension is not installed on this PostgreSQL server.');
		}

		$config = new SemanticSearchConfig(dimensions: 64, apiKey: 'sk-test', apiKeySource: 'env');
		$status = $schemaManager->ensureSchema($config);
		self::assertTrue($status->schemaReady);

		$now = new \DateTimeImmutable();
		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$site->setProperties(new ArrayCollection());
		$site->setProperty('name', 'Vector Site');
		$this->entityManager->persist($site);
		$this->entityManager->flush();

		$page = new Page();
		$page->setSite($site);
		$page->setCreatorId(0);
		$page->setCreatedDate($now);
		$page->setIsPublished(true);
		$page->setProperties(new ArrayCollection());
		$page->setProperty('title', 'Annual Retreat Policy');
		$this->entityManager->persist($page);
		$this->entityManager->flush();

		$slug = 'it_vec_'.bin2hex(random_bytes(4));
		$index = new SearchIndex($slug, 'Vector Frontend', SearchIndexType::Frontend);
		$index->addField(new SearchIndexField('title', SearchFieldSourceType::Property, 'title')->setWeight(4));

		/** @var PostgreSQLSearchEngine $lexical */
		$lexical = $container->get(PostgreSQLSearchEngine::class);
		$lexical->rebuildIndex($index);

		$connection = $this->entityManager->getConnection();
		$vecLiteral = $schemaManager->formatVectorLiteral(array_fill(0, 64, 0.125), 64);
		$connection->executeStatement(
			sprintf(
				'INSERT INTO %s (index_slug, object_type, object_id, chunk_index, content_hash, provider, model, dimensions, chunk_excerpt, embedding) VALUES (:slug, :type, :id, 0, :hash, :provider, :model, 64, :excerpt, CAST(:vec AS vector))',
				$schemaManager->getTableName(),
			),
			[
				'slug' => $slug,
				'type' => 'page',
				'id' => $page->getId(),
				'hash' => str_repeat('a', 64),
				'provider' => 'openai',
				'model' => 'text-embedding-3-small',
				'excerpt' => 'Live pgvector chunk',
				'vec' => $vecLiteral,
			],
		);

		$app = new Application();
		$appCfg = new Configuration([
			'plugins' => [
				'configuration' => [
					SemanticSearchConfig::PLUGIN_SLUG => [
						'provider' => 'openai',
						'dimensions' => 64,
						'hybridIndexSlugs' => [$slug],
					],
				],
			],
		]);
		$appCfg->enablePlugin(SemanticSearchConfig::PLUGIN_SLUG);
		$app->setConfiguration($appCfg);
		$appRepo = self::createStub(ApplicationRepository::class);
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
		$activationChecker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class), self::createStub(ApplicationRegistry::class), $appRepo);
		$configResolver = new SemanticSearchConfigResolver(self::createStub(ApplicationRegistry::class), $appRepo, null, 'openai', '', 'text-embedding-3-small', 64, 'sk-test');
		$responsePayload = json_encode([
			'data' => [['index' => 0, 'embedding' => array_fill(0, 64, 0.125)]],
		], JSON_THROW_ON_ERROR);
		$mockHttp = new MockHttpClient([
			new MockResponse($responsePayload),
			new MockResponse($responsePayload),
		]);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = $container->get(DatabaseTableNameResolver::class);

		$executor = new HybridSearchExecutor(
			$this->entityManager,
			$lexical,
			$configResolver,
			$activationChecker,
			$schemaManager,
			new QueryEmbeddingCache(new EmbeddingProviderRegistry([new OpenAiCompatibleEmbeddingProvider($mockHttp)])),
			$tableNames,
			new PostgreSQLSearchSqlHelper(),
		);

		$hybridParams = new SearchParams(mode: SearchParams::MODE_HYBRID, includeScoreDetails: true)->
			withAssetAccess($site->getId(), false, false, ['page']);
		$hybridResult = $executor->search($index, $hybridParams, 'outdoor retreat');
		self::assertFalse($hybridResult->degraded, 'Hybrid search degraded: '.($hybridResult->degradedReason ?? 'unknown'));
		self::assertSame(SearchParams::MODE_HYBRID, $hybridResult->mode);
		self::assertCount(1, $hybridResult->hits);
		self::assertSame($page->getId(), $hybridResult->hits[0]->id);

		$semanticParams = new SearchParams(mode: SearchParams::MODE_SEMANTIC, highlight: false)->
			withAssetAccess($site->getId(), false, false, ['page']);
		$semanticResult = $executor->search($index, $semanticParams, 'outdoor retreat');
		self::assertFalse($semanticResult->degraded, 'Semantic search degraded: '.($semanticResult->degradedReason ?? 'unknown'));
		self::assertSame(SearchParams::MODE_SEMANTIC, $semanticResult->mode);
		self::assertCount(1, $semanticResult->hits);
		self::assertSame($page->getId(), $semanticResult->hits[0]->id);

		// Unpublished & expired pages must be excluded/evicted from search results.
		$draftPage = new Page();
		$draftPage->setSite($site);
		$draftPage->setCreatorId(0);
		$draftPage->setCreatedDate($now);
		$draftPage->setIsPublished(false);
		$draftPage->setProperties(new ArrayCollection());
		$draftPage->setProperty('title', 'Unpublished Retreat secret');
		$this->entityManager->persist($draftPage);

		$expiredPage = new Page();
		$expiredPage->setSite($site);
		$expiredPage->setCreatorId(0);
		$expiredPage->setCreatedDate($now);
		$expiredPage->setIsPublished(true);
		$expiredPage->setUnpublishAt($now->modify('-1 hour'));
		$expiredPage->setProperties(new ArrayCollection());
		$expiredPage->setProperty('title', 'Expired Retreat notice');
		$this->entityManager->persist($expiredPage);
		$this->entityManager->flush();

		$lexicalParams = new SearchParams()->withAssetAccess($site->getId(), false, false, ['page']);
		$afterHits = $lexical->search($index, $lexicalParams, 'Retreat');
		$hitIds = array_map(static fn ($h): string => (string) $h->id, $afterHits->hits);
		self::assertContains((string) $page->getId(), $hitIds);
		self::assertNotContains((string) $draftPage->getId(), $hitIds);
		self::assertNotContains((string) $expiredPage->getId(), $hitIds);
	}
}
