<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\Extension\SemanticSearch\Search\SimilarObjectsQuery;
use iikiti\Extension\SemanticSearch\Search\SourceVectorLoader;
use iikiti\Extension\SemanticSearch\Search\VectorQueryRunner;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RelatedContentVectorIntegrationTest extends KernelTestCase
{
	use ContainerServiceTrait;

	public function testSimilarObjectsQuerySkipsGracefullyOrRunsWithPgvector(): void
	{
		self::bootKernel();
		$schemaManager = self::getService(VectorSchemaManager::class);
		$capability = $schemaManager->probeCapability();
		if (!$capability->installed || !$capability->schemaReady) {
			self::markTestSkipped('pgvector extension or search_embeddings schema is not active in test database.');
		}

		$connection = self::getService(Connection::class);
		$tableNames = self::getService(DatabaseTableNameResolver::class);
		$config = new SemanticSearchConfig(dimensions: 64);

		$query = new SimilarObjectsQuery(
			$connection,
			$schemaManager,
			new SourceVectorLoader($connection, $schemaManager),
			new VectorQueryRunner(),
			$tableNames,
		);
		$index = new SearchIndex('frontend', 'Frontend');

		// Non-existent source returns [] immediately via SourceVectorLoader.
		$results = $query->findSimilar($index, $config, $capability, 1, 'page', 999999999, 6, ['page']);
		self::assertSame([], $results);
	}
}
