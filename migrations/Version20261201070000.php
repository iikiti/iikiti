<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Remediation migration:
 * - Normalizes mixed-case page_route_paths & objects.page_path to lowercase (collision-guarded).
 * - Scopes content_type_slug_registry uniqueness to (site_id, slug) via 3-step backfill.
 * - Adds partial taxonomy indexes on objects(site_id, term_slug) & objects(site_id, term_path).
 */
final class Version20261201070000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Lowercase page paths, site-scope content_type_slug_registry, and add taxonomy term indexes.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('This migration requires PostgreSQL.');
		}

		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedTable($schemaName, 'objects');
		$identity = $this->qualifiedTable($schemaName, 'object_identity');
		$pageRoutes = $this->qualifiedTable($schemaName, 'page_route_paths');
		$ctRegistry = $this->qualifiedTable($schemaName, 'content_type_slug_registry');

		// 1. Collision-guarded lowercase normalization for page_route_paths and objects.page_path.
		$this->addSql(sprintf(
			<<<'SQL'
				DELETE FROM %s prp
				WHERE prp.path <> LOWER(prp.path)
				  AND EXISTS (
					SELECT 1 FROM %s other
					WHERE other.site_id = prp.site_id
					  AND LOWER(other.path) = LOWER(prp.path)
					  AND (other.path = LOWER(other.path) OR other.page_id < prp.page_id)
				  )
				SQL,
			$pageRoutes,
			$pageRoutes,
		));
		$this->addSql(sprintf(
			'UPDATE %s SET path = LOWER(path) WHERE path <> LOWER(path)',
			$pageRoutes,
		));
		$this->addSql(sprintf(
			<<<'SQL'
				UPDATE %s o
				SET page_path = prp.path
				FROM %s prp
				WHERE prp.page_id = o.id
				  AND (o.page_path IS DISTINCT FROM prp.path)
				SQL,
			$objects,
			$pageRoutes,
		));
		$this->addSql(sprintf(
			<<<'SQL'
				UPDATE %s o
				SET page_path = NULL
				WHERE o.page_path IS NOT NULL
				  AND NOT EXISTS (SELECT 1 FROM %s prp WHERE prp.page_id = o.id)
				SQL,
			$objects,
			$pageRoutes,
		));

		// 2. Site-scope content_type_slug_registry to (site_id, slug) in 3 safe steps.
		$this->addSql(sprintf(
			'ALTER TABLE %s ADD COLUMN IF NOT EXISTS site_id BIGINT DEFAULT NULL',
			$ctRegistry,
		));
		$this->addSql(sprintf(
			<<<'SQL'
				UPDATE %s reg
				SET site_id = COALESCE((SELECT oi.site_id FROM %s oi WHERE oi.id = reg.content_type_id), 0)
				WHERE reg.site_id IS NULL
				SQL,
			$ctRegistry,
			$identity,
		));
		$this->addSql(sprintf(
			'ALTER TABLE %s ALTER COLUMN site_id SET NOT NULL',
			$ctRegistry,
		));
		$this->addSql(sprintf(
			'ALTER TABLE %s DROP CONSTRAINT IF EXISTS uq_ct_slug',
			$ctRegistry,
		));
		$this->addSql(sprintf(
			'ALTER TABLE %s ADD CONSTRAINT uq_ct_slug_site UNIQUE (site_id, slug)',
			$ctRegistry,
		));

		// 3. Partial indexes for taxonomy slug and hierarchical path queries.
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_objects_site_term_slug ON %s (site_id, term_slug) WHERE term_taxonomy_id IS NOT NULL',
			$objects,
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_objects_site_term_path ON %s (site_id, term_path varchar_pattern_ops) WHERE term_taxonomy_id IS NOT NULL',
			$objects,
		));
	}

	public function down(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('This migration requires PostgreSQL.');
		}

		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$ctRegistry = $this->qualifiedTable($schemaName, 'content_type_slug_registry');
		$idxSlug = $this->qualifiedTable($schemaName, 'idx_objects_site_term_slug');
		$idxPath = $this->qualifiedTable($schemaName, 'idx_objects_site_term_path');

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $idxSlug));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $idxPath));
		$this->addSql(sprintf('ALTER TABLE %s DROP CONSTRAINT IF EXISTS uq_ct_slug_site', $ctRegistry));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS site_id', $ctRegistry));
		// Precondition: fails if cross-site duplicate content type slugs exist.
		$this->addSql(sprintf('ALTER TABLE %s ADD CONSTRAINT uq_ct_slug UNIQUE (slug)', $ctRegistry));
	}

	private function qualifiedTable(?string $schemaName, string $table): string
	{
		$quotedTable = $this->connection->quoteSingleIdentifier($table);

		return null !== $schemaName && '' !== $schemaName ?
			$this->connection->quoteSingleIdentifier($schemaName).'.'.$quotedTable :
			$quotedTable;
	}
}
