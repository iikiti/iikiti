<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\SemanticSearch\Search\SimilarObjectsQuery;
use iikiti\Extension\SemanticSearch\Search\SourceVectorLoader;
use iikiti\Extension\SemanticSearch\Search\VectorQueryRunner;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\VectorCapabilityStatus;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use PHPUnit\Framework\TestCase;

final class VectorSimilarityProviderTest extends TestCase
{
	public function testSourceVectorLoaderReturnsNullForInvalidInputs(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::never())->method('fetchOne');

		$entityManager = $this->createStub(EntityManagerInterface::class);
		$entityManager->method('getConnection')->willReturn($connection);
		$schemaManager = new VectorSchemaManager($entityManager, new DatabaseTableNameResolver($connection, 'public'));

		$loader = new SourceVectorLoader($connection, $schemaManager);
		$config = new SemanticSearchConfig();

		self::assertNull($loader->loadAverageVectorLiteral('frontend', 'page', 0, $config));
		self::assertNull($loader->loadAverageVectorLiteral('frontend', '', 10, $config));
	}

	public function testSimilarObjectsQueryReturnsEmptyWhenNoSourceVectorExists(): void
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('fetchOne')->willReturn(false);

		$entityManager = $this->createStub(EntityManagerInterface::class);
		$entityManager->method('getConnection')->willReturn($connection);
		$tableNames = new DatabaseTableNameResolver($connection, 'public');
		$schemaManager = new VectorSchemaManager($entityManager, $tableNames);

		$query = new SimilarObjectsQuery(
			$connection,
			$schemaManager,
			new SourceVectorLoader($connection, $schemaManager),
			new VectorQueryRunner(),
			$tableNames,
		);

		$index = new \iikiti\CMS\Search\Entity\SearchIndex('frontend', 'Frontend');
		$capability = new VectorCapabilityStatus(
			available: true,
			installed: true,
			availableVersion: '0.8.0',
			installedVersion: '0.8.0',
			schemaReady: true,
			halfvecSupported: true,
			iterativeScanSupported: true,
			message: 'ok',
		);

		$hits = $query->findSimilar($index, new SemanticSearchConfig(), $capability, 1, 'page', 42, 6, ['page']);
		self::assertSame([], $hits);
	}
}
