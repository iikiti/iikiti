<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Fake {
	use iikiti\CMS\Doctrine\Attribute\SiteScopedTable;

	#[SiteScopedTable('comm_messages')]
	final class FakeSiteScopedEntity
	{
	}
}

namespace iikiti\CMS\Tests\Unit\Doctrine {
	use Doctrine\DBAL\Connection;
	use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
	use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
	use Doctrine\ORM\Mapping\ClassMetadata;
	use Doctrine\Persistence\Mapping\RuntimeReflectionService;
	use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
	use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
	use iikiti\CMS\Doctrine\SchemaListener;
	use iikiti\CMS\Doctrine\SiteTableRegistry;
	use iikiti\CMS\Entity\Fake\FakeSiteScopedEntity;
	use PHPUnit\Framework\TestCase;

	final class SiteTableNamingTest extends TestCase
	{
		public function testFormatAndStripSiteTableName(): void
		{
			self::assertSame('site_42_comm_messages', SiteTableRegistry::formatSiteTableName('comm_messages', 42));
			self::assertSame('comm_messages', SiteTableRegistry::stripSitePrefix('site_42_comm_messages'));
			self::assertSame('objects', SiteTableRegistry::stripSitePrefix('objects'));
		}

		public function testRejectsInvalidSiteIdOrBaseTableName(): void
		{
			$this->expectException(\InvalidArgumentException::class);
			SiteTableRegistry::formatSiteTableName('comm_messages', 0);
		}

		public function testDatabaseTableNameResolverResolvesSiteTable(): void
		{
			$connection = $this->createConnection();
			$resolver = new DatabaseTableNameResolver($connection, 'iikiti_iikiti');

			self::assertSame('"iikiti_iikiti"."site_7_objects"', $resolver->resolveSiteTable('objects', 7));
			self::assertSame('"iikiti_iikiti"."object_lookup"', $resolver->resolve('object_lookup'));
		}

		public function testSchemaListenerPrefixesSiteScopedEntityOnSiteRuntime(): void
		{
			$metadata = new ClassMetadata(FakeSiteScopedEntity::class);
			$metadata->initializeReflection(new RuntimeReflectionService());
			$metadata->setPrimaryTable(['name' => 'comm_messages']);

			$listener = new SchemaListener('iikiti_iikiti', 'site_runtime', 5);
			$args = self::createStub(LoadClassMetadataEventArgs::class);
			$args->method('getClassMetadata')->willReturn($metadata);

			$listener->loadClassMetadata($args);

			self::assertSame('iikiti_iikiti', $metadata->table['schema'] ?? null);
			self::assertSame('site_5_comm_messages', $metadata->getTableName());
		}

		public function testSchemaListenerDoesNotPrefixInControlPlaneMode(): void
		{
			$metadata = new ClassMetadata(FakeSiteScopedEntity::class);
			$metadata->initializeReflection(new RuntimeReflectionService());
			$metadata->setPrimaryTable(['name' => 'comm_messages']);

			$listener = new SchemaListener('iikiti_iikiti', 'control_plane', 5);
			$args = self::createStub(LoadClassMetadataEventArgs::class);
			$args->method('getClassMetadata')->willReturn($metadata);

			$listener->loadClassMetadata($args);

			self::assertSame('comm_messages', $metadata->getTableName());
		}

		public function testObjectLookupViewBuilderBuildsSitePrefixedViewWithoutSiteId(): void
		{
			$connection = $this->createConnection();
			$builder = new ObjectLookupViewBuilder();

			$sqls = $builder->buildSiteCreateSql(
				$connection,
				'public',
				3,
				['id', 'created_date', 'type', 'token', 'slug', 'asset_public_token', 'icon_set_id', 'icon_name', 'api_token_user_id'],
			);

			self::assertCount(7, $sqls);
			self::assertStringContainsString('CREATE VIEW "public"."site_3_object_lookup"', $sqls[0]);
			self::assertStringContainsString('"public"."site_3_object_identity"', $sqls[0]);
			self::assertStringContainsString('"public"."site_3_objects"', $sqls[0]);
			self::assertStringNotContainsString('site_id', $sqls[0]);
			self::assertStringContainsString('iikiti_site_3_object_lookup_insert', $sqls[1]);
			self::assertStringContainsString('WHERE id = NEW.id AND created_date = NEW.created_date', $sqls[2]);
			self::assertStringNotContainsString('site_id', $sqls[2]);
		}

		public function testObjectLookupViewBuilderRejectsSiteIdColumnForSitePrefixedView(): void
		{
			$connection = $this->createConnection();
			$builder = new ObjectLookupViewBuilder();

			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionMessage('site_id');
			$builder->buildSiteCreateSql(
				$connection,
				'public',
				3,
				['id', 'site_id', 'created_date', 'type'],
			);
		}

		private function createConnection(): Connection
		{
			$connection = self::createStub(Connection::class);
			$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
			$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => '"'.$id.'"');
			$connection->method('quote')->willReturnCallback(static fn (string $v): string => "'".$v."'");

			return $connection;
		}
	}
}
