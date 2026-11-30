<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Strategy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchEngine;
use PHPUnit\Framework\TestCase;

final class PostgreSQLSearchEngineTest extends TestCase
{
	public function testGetName(): void
	{
		$engine = $this->createEngine('');

		self::assertSame('postgresql', $engine->getName());
	}

	public function testGetLabel(): void
	{
		$engine = $this->createEngine('');

		self::assertSame('PostgreSQL Full-Text Search', $engine->getLabel());
	}

	public function testGetDefaultLanguage(): void
	{
		$engine = $this->createEngine('');

		self::assertSame('english', $engine->getDefaultLanguage());
	}

	public function testGetIndexTableNameWithoutSchema(): void
	{
		$engine = $this->createEngine('');
		$index = new SearchIndex('frontend', 'Front-end Search');

		self::assertSame('search_frontend', $engine->getIndexTableName($index));
	}

	public function testGetIndexTableNameWithSchema(): void
	{
		$engine = $this->createEngine('my_schema');
		$index = new SearchIndex('frontend', 'Front-end Search');

		self::assertSame('my_schema.search_frontend', $engine->getIndexTableName($index));
	}

	public function testGetIndexTableNameSlugSanitization(): void
	{
		$engine = $this->createEngine('');
		$index = new SearchIndex('my-complex/index', 'Test');

		self::assertSame('search_my_complex_index', $engine->getIndexTableName($index));
	}

	public function testBuildIndexColumns(): void
	{
		$engine = $this->createEngine('');
		$index = new SearchIndex('test', 'Test');

		$columns = $engine->buildIndexColumns($index);

		self::assertCount(5, $columns);
		self::assertStringContainsString('object_type', $columns[0]);
		self::assertStringContainsString('object_id', $columns[1]);
		self::assertStringContainsString('search_vector', $columns[2]);
		self::assertStringContainsString('data', $columns[3]);
	}

	public function testDropIndexRejectsSystemLocked(): void
	{
		$engine = $this->createEngine('');
		$index = new SearchIndex('admin', 'Admin', SearchIndexType::Admin);
		$index->setSystemLocked(true);

		$this->expectException(\iikiti\CMS\Search\Exception\SystemLockedException::class);

		$engine->dropIndex($index);
	}

	public function testExtractedContentIsNotReturnedInSearchHitData(): void
	{
		$engine = $this->createEngine('');
		$index = new SearchIndex('frontend', 'Front-end Search');
		$method = new \ReflectionMethod($engine, 'buildDataExpression');

		self::assertSame("'{}'::jsonb", $method->invoke($engine, $index));
	}

	public function testCreateIndexUsesSafeTrigramExpression(): void
	{
		$statements = [];
		$connection = self::createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\PostgreSQLPlatform());
		$connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
			$statements[] = $sql;

			return 0;
		});
		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$engine = new PostgreSQLSearchEngine($em, 'cms');
		$index = new SearchIndex('frontend', 'Frontend');
		$index->setOptions(['use_trgm' => true]);
		$engine->createIndex($index);

		self::assertStringContainsString(
			"USING GIN ((COALESCE(NULLIF(data->>'title', ''), data->>'name')) gin_trgm_ops)",
			implode("\n", $statements),
		);
	}

	public function testBuildFieldExpressionRejectsVirtualAndUnsafeColumns(): void
	{
		$engine = $this->createEngine('');
		$method = new \ReflectionMethod($engine, 'buildFieldExpression');

		$virtual = new \iikiti\CMS\Search\Entity\SearchIndexField('v', \iikiti\CMS\Search\Enum\SearchFieldSourceType::Virtual, '1');
		$unsafeCol = new \iikiti\CMS\Search\Entity\SearchIndexField('tok', \iikiti\CMS\Search\Enum\SearchFieldSourceType::Column, 'token');

		$this->expectException(\InvalidArgumentException::class);
		try {
			$method->invoke($engine, $virtual);
		} catch (\InvalidArgumentException) {
			$method->invoke($engine, $unsafeCol);
		}
	}

	public function testSearchRestrictsAssetsToGrantedSiteAndVisibility(): void
	{
		$result = self::createStub(Result::class);
		$result->method('fetchAllAssociative')->willReturn([]);
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::once())->
			method('executeQuery')->
			with(
				self::callback(static fn (string $sql): bool => str_contains($sql, 'digital_asset_site_grants') &&
					str_contains($sql, "asset_object.asset_visibility = 'public'") &&
					str_contains($sql, "asset_object.asset_expiry_action = 'make_private'") &&
					str_contains($sql, 'site_object.site_id = :asset_site_id') &&
					strrpos($sql, 'ORDER BY') > strrpos($sql, 'AND indexed.data')),
				self::callback(static fn (array $parameters): bool => 42 === $parameters['asset_site_id'] &&
					false === $parameters['include_private_assets'] &&
					'category' === $parameters['fkey_0'] &&
					'pdf' === $parameters['fval_0']),
				self::callback(static fn (array $types): bool => ParameterType::BOOLEAN === ($types['include_private_assets'] ?? null)),
			)->
			willReturn($result);
		$entityManager = self::createStub(EntityManagerInterface::class);
		$entityManager->method('getConnection')->willReturn($connection);
		$engine = new PostgreSQLSearchEngine($entityManager, 'cms_schema');

		$engine->search(
			new SearchIndex('frontend', 'Front-end Search'),
			(new SearchParams(filters: ['category' => 'pdf']))->withAssetAccess(42, false),
			'document',
		);
	}

	public function testBuildReindexQueryOmitsDeletedAtAndCastsTypesSafely(): void
	{
		$connection = self::createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\PostgreSQLPlatform());
		$connection->method('createQueryBuilder')->willReturnCallback(
			static fn (): \Doctrine\DBAL\Query\QueryBuilder => new \Doctrine\DBAL\Query\QueryBuilder($connection),
		);
		$entityManager = self::createStub(EntityManagerInterface::class);
		$entityManager->method('getConnection')->willReturn($connection);

		$engine = new PostgreSQLSearchEngine($entityManager, 'cms_schema');
		$index = new SearchIndex('admin', 'Admin');
		$index->addField(new \iikiti\CMS\Search\Entity\SearchIndexField('id', \iikiti\CMS\Search\Enum\SearchFieldSourceType::Column, 'id'));
		$index->addField(new \iikiti\CMS\Search\Entity\SearchIndexField('created_date', \iikiti\CMS\Search\Enum\SearchFieldSourceType::Column, 'created_date'));

		$sql = $engine->buildReindexQuery($index)->getSQL();

		self::assertStringNotContainsString('deleted_at', $sql);
		self::assertStringContainsString("lower(o.type) <> 'apitoken'", $sql);
		self::assertStringContainsString("COALESCE((o.id)::text, '')", $sql);
		self::assertStringContainsString("COALESCE((o.created_date)::text, '')", $sql);
	}

	public function testAutocompleteEscapesLikeWildcards(): void
	{
		$result = self::createStub(Result::class);
		$result->method('fetchAllAssociative')->willReturn([]);
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::once())->
			method('executeQuery')->
			with(
				self::callback(static fn (string $sql): bool => str_contains($sql, "ILIKE :pattern ESCAPE '\'")),
				self::callback(static fn (array $parameters): bool => '100\\%\\_off%' === $parameters['pattern']),
				self::anything(),
			)->
			willReturn($result);
		$entityManager = self::createStub(EntityManagerInterface::class);
		$entityManager->method('getConnection')->willReturn($connection);

		$engine = new PostgreSQLSearchEngine($entityManager, '');
		$engine->autocomplete(new SearchIndex('frontend', 'Frontend'), '100%_off', 10);
	}

	public function testSearchFailsClosedWithoutSiteAndSanitizesLanguageAndFilterKeys(): void
	{
		$result = self::createStub(Result::class);
		$result->method('fetchAllAssociative')->willReturn([
			[
				'object_type' => 'Page',
				'object_id' => 10,
				'data' => '{"title":"Refund Policy"}',
				'rank' => 0.75,
				'total_count' => 14,
				'headline' => '__IIKITI_HL_START__Refund__IIKITI_HL_END__ <script>alert(1)</script> Policy',
			],
		]);
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::once())->
			method('executeQuery')->
			with(
				self::callback(static fn (string $sql): bool => str_contains($sql, "PLAINTO_TSQUERY('english', :query)") &&
					!str_contains($sql, 'DROP TABLE') &&
					str_contains($sql, ':fkey_0 = :fval_0')),
				self::callback(static fn (array $parameters): bool => -1 === $parameters['asset_site_id'] &&
					"cat' OR 1=1; DROP TABLE users;--" === $parameters['fkey_0']),
				self::callback(static fn (array $types): bool => ParameterType::BOOLEAN === ($types['include_private_assets'] ?? null)),
			)->
			willReturn($result);

		$entityManager = self::createStub(EntityManagerInterface::class);
		$entityManager->method('getConnection')->willReturn($connection);
		$engine = new PostgreSQLSearchEngine($entityManager, '');

		$index = new SearchIndex('frontend', 'Frontend');
		$index->addField(new \iikiti\CMS\Search\Entity\SearchIndexField('title', \iikiti\CMS\Search\Enum\SearchFieldSourceType::Property, 'title'));

		$searchResult = $engine->search(
			$index,
			new SearchParams(
				language: 'english; DROP TABLE users;',
				filters: ["cat' OR 1=1; DROP TABLE users;--" => 'policy'],
			),
			'refund',
		);

		self::assertSame(14, $searchResult->total);
		self::assertCount(1, $searchResult->hits);
		self::assertSame('<mark>Refund</mark> &lt;script&gt;alert(1)&lt;/script&gt; Policy', $searchResult->hits[0]->highlights['snippet']);
	}

	private function createEngine(string $schema): PostgreSQLSearchEngine
	{
		$connection = self::createStub(Connection::class);
		// A real platform instance avoids generating a doubled PostgreSQLPlatform
		// class, which exhausted memory when the suite ran in full.
		$connection->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\PostgreSQLPlatform());
		$connection->method('executeStatement')->willReturn(0);
		$connection->method('fetchOne')->willReturn(1);

		$entityManager = self::createStub(EntityManagerInterface::class);
		$entityManager->method('getConnection')->willReturn($connection);

		return new PostgreSQLSearchEngine($entityManager, $schema);
	}
}
