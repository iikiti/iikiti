<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\VectorCapabilityStatus;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use PHPUnit\Framework\TestCase;

final class VectorSchemaManagerTest extends TestCase
{
	public function testVectorCastTypeAndFormatVectorLiteralBoundaries(): void
	{
		$connection = $this->createStub(Connection::class);
		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$manager = new VectorSchemaManager($em, new DatabaseTableNameResolver($connection, 'cms'), new PostgreSQLSearchSqlHelper());

		$statusNoHalfvec = new VectorCapabilityStatus(true, true, '0.6.0', '0.6.0', true, false, false, 'ok');
		$statusHalfvec = new VectorCapabilityStatus(true, true, '0.8.0', '0.8.0', true, true, true, 'ok');

		self::assertSame('vector(2000)', $manager->vectorCastType(2000, $statusNoHalfvec));
		self::assertNull($manager->vectorCastType(2001, $statusNoHalfvec));
		self::assertSame('halfvec(3072)', $manager->vectorCastType(3072, $statusHalfvec));
		self::assertNull($manager->vectorCastType(4001, $statusHalfvec));

		self::assertSame('[0.25000000,0.50000000,0.75000000]', $manager->formatVectorLiteral([0.25, 0.5, 0.75], 3));

		$this->expectException(\InvalidArgumentException::class);
		$manager->formatVectorLiteral([0.0, 0.0, 0.0], 3);
	}

	public function testEnsureSchemaCreatesTableLookupIndexesAndPartialHnsw(): void
	{
		$statements = [];
		$connection = $this->createStub(Connection::class);
		$connection->method('quote')->willReturnCallback(static fn (mixed $v): string => "'".(string) $v."'");
		$probeCalls = 0;
		$connection->method('fetchAssociative')->willReturnCallback(static function () use (&$probeCalls): array {
			++$probeCalls;

			return 1 === $probeCalls
				? ['default_version' => '0.8.0', 'installed_version' => null]
				: ['default_version' => '0.8.0', 'installed_version' => '0.8.0'];
		});
		$connection->method('fetchOne')->willReturnOnConsecutiveCalls(false, 1);
		$connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
			$statements[] = $sql;

			return 0;
		});

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$manager = new VectorSchemaManager($em, new DatabaseTableNameResolver($connection, 'cms'), new PostgreSQLSearchSqlHelper());
		$manager->ensureSchema(new SemanticSearchConfig(dimensions: 3072, apiKey: 'sk-test'));

		$joined = implode("\n", $statements);
		self::assertStringContainsString('CREATE EXTENSION IF NOT EXISTS vector', $joined);
		self::assertStringContainsString('CREATE TABLE IF NOT EXISTS cms.search_embeddings', $joined);
		self::assertStringContainsString('CREATE INDEX IF NOT EXISTS idx_sem_emb_lookup', $joined);
		self::assertStringContainsString('USING hnsw (((embedding::halfvec(3072))) halfvec_cosine_ops)', $joined);
	}
}
