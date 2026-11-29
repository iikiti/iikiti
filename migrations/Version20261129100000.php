<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\SitePartitionManager;

/**
 * Immutable content revision history: site/quarter partitioned `content_revisions`
 * (same layout as `objects`), the non-partitioned per-target revision number
 * allocator, and the row triggers that enforce append-only semantics.
 */
final class Version20261129100000 extends AbstractMigration
{
	private const KINDS = ['autosave', 'checkpoint', 'publish', 'settings_publish', 'restore', 'replace', 'import'];

	private string $schemaName;

	public function getDescription(): string
	{
		return 'Create partitioned append-only content_revisions, content_revision_heads and immutability triggers.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Content revisions require PostgreSQL.');
		}
		$serverVersion = (int) $this->connection->fetchOne('SHOW server_version_num');
		if ($serverVersion < 130000) {
			throw new \RuntimeException(sprintf('Content revisions need PostgreSQL 13 or newer (row triggers on partitioned tables); this server reports server_version_num=%d.', $serverVersion));
		}

		$this->schemaName = $this->schemaName();
		$revisions = $this->table('content_revisions');
		$heads = $this->table('content_revision_heads');
		$identity = $this->table('object_identity');
		$sequence = $this->table('content_revisions_id_seq');

		$this->addSql(sprintf('CREATE SEQUENCE %s', $sequence));
		$this->addSql(sprintf(
			'CREATE TABLE %s ('.
			'id BIGINT NOT NULL DEFAULT nextval(%s::regclass), '.
			'site_id BIGINT NOT NULL, '.
			'created_date TIMESTAMP WITHOUT TIME ZONE NOT NULL, '.
			'target_type VARCHAR(64) NOT NULL, '.
			'target_id BIGINT NOT NULL, '.
			'revision_number INT NOT NULL, '.
			'kind VARCHAR(24) NOT NULL, '.
			'state VARCHAR(16) NOT NULL, '.
			'blocks JSONB DEFAULT NULL, '.
			'settings JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'content_hash CHAR(64) NOT NULL, '.
			'schema_version SMALLINT NOT NULL DEFAULT 1, '.
			'author_id BIGINT DEFAULT NULL, '.
			'author_label VARCHAR(255) DEFAULT NULL, '.
			'change_note TEXT DEFAULT NULL, '.
			'metadata JSONB DEFAULT NULL, '.
			'CONSTRAINT content_revisions_pkey PRIMARY KEY (site_id, created_date, id), '.
			'CONSTRAINT chk_content_revisions_kind CHECK (kind IN (%s)), '.
			'CONSTRAINT chk_content_revisions_state CHECK (state IN (\'draft\', \'published\')), '.
			'CONSTRAINT chk_content_revisions_number CHECK (revision_number > 0)'.
			') PARTITION BY LIST (site_id)',
			$revisions,
			$this->connection->quote($sequence),
			implode(', ', array_map($this->connection->quote(...), self::KINDS)),
		));
		$this->addSql(sprintf('ALTER SEQUENCE %s OWNED BY %s.id', $sequence, $revisions));
		$this->addSql(sprintf(
			'ALTER TABLE %s ADD CONSTRAINT fk_content_revisions_target FOREIGN KEY (target_id) REFERENCES %s (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE',
			$revisions,
			$identity,
		));
		$this->addSql(sprintf('CREATE INDEX idx_content_revisions_target ON %s (site_id, target_type, target_id, revision_number DESC)', $revisions));
		$this->addSql(sprintf('CREATE INDEX idx_content_revisions_kind ON %s (site_id, kind, created_date)', $revisions));
		$this->addSql(sprintf('CREATE INDEX idx_content_revisions_author ON %s (author_id) WHERE author_id IS NOT NULL', $revisions));

		$this->addSql(sprintf(
			'CREATE TABLE %s (target_type VARCHAR(64) NOT NULL, target_id BIGINT NOT NULL, last_revision_number INT NOT NULL, PRIMARY KEY (target_type, target_id))',
			$heads,
		));
		$this->addSql(sprintf(
			'ALTER TABLE %s ADD CONSTRAINT fk_content_revision_heads_target FOREIGN KEY (target_id) REFERENCES %s (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE',
			$heads,
			$identity,
		));

		$this->createInitialPartitions($revisions);
		$this->createTriggers($revisions, $identity);
	}

	public function down(Schema $schema): void
	{
		$this->schemaName = $this->schemaName();
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('content_revision_heads')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('content_revisions')));
		$this->addSql(sprintf('DROP SEQUENCE IF EXISTS %s', $this->table('content_revisions_id_seq')));
		foreach (['before_insert', 'before_update', 'before_delete'] as $suffix) {
			$this->addSql(sprintf('DROP FUNCTION IF EXISTS %s()', $this->table('iikiti_content_revisions_'.$suffix)));
		}
	}

	private function createInitialPartitions(string $revisions): void
	{
		$siteIds = $this->connection->fetchFirstColumn(sprintf(
			"SELECT id::text FROM %s WHERE lower(type) = 'site' UNION SELECT '0' ORDER BY 1",
			$this->table('objects'),
		));
		$currentQuarter = self::quarterStart(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

		foreach ($siteIds as $rawSiteId) {
			$siteId = SitePartitionManager::normalizeSiteId((string) $rawSiteId);
			$sitePartition = $this->table(sprintf('content_revisions_site_%s', $siteId));
			$this->addSql(sprintf(
				'CREATE TABLE %s PARTITION OF %s FOR VALUES IN (%s) PARTITION BY RANGE (%s)',
				$sitePartition,
				$revisions,
				$siteId,
				$this->connection->quoteSingleIdentifier('created_date'),
			));
			for ($offset = 0; $offset < 4; ++$offset) {
				$start = $currentQuarter->modify(sprintf('+%d months', 3 * $offset));
				$quarter = intdiv((int) $start->format('n') - 1, 3) + 1;
				$this->addSql(sprintf(
					'CREATE TABLE %s PARTITION OF %s FOR VALUES FROM (%s) TO (%s)',
					$this->table(sprintf('content_revisions_site_%s_%04d_q%d', $siteId, $start->format('Y'), $quarter)),
					$sitePartition,
					$this->connection->quote($start->format('Y-m-d')),
					$this->connection->quote($start->modify('+3 months')->format('Y-m-d')),
				));
			}
		}
	}

	private function createTriggers(string $revisions, string $identity): void
	{
		$replacements = ['{identity}' => $identity];
		$insertFunction = $this->table('iikiti_content_revisions_before_insert');
		$updateFunction = $this->table('iikiti_content_revisions_before_update');
		$deleteFunction = $this->table('iikiti_content_revisions_before_delete');

		// The revision's site must always be the target's canonical site (object_identity.site_id).
		$this->addSql(strtr(
			'CREATE FUNCTION '.$insertFunction.'() RETURNS TRIGGER LANGUAGE plpgsql AS $iikiti$ '.
			'DECLARE identity_site BIGINT; '.
			'BEGIN '.
			'SELECT site_id INTO identity_site FROM {identity} WHERE id = NEW.target_id; '.
			'IF identity_site IS NULL OR identity_site <> NEW.site_id THEN '.
			'RAISE EXCEPTION \'content revision site % does not match the site of target %\', NEW.site_id, NEW.target_id USING ERRCODE = \'integrity_constraint_violation\'; '.
			'END IF; '.
			'RETURN NEW; '.
			'END $iikiti$',
			$replacements,
		));

		// Allowed: author redaction (author_id/author_label -> NULL only) or following the target to its new site.
		$this->addSql(strtr(
			'CREATE FUNCTION '.$updateFunction.'() RETURNS TRIGGER LANGUAGE plpgsql AS $iikiti$ '.
			'DECLARE identity_site BIGINT; '.
			'BEGIN '.
			'IF (NEW.author_id IS NULL OR NEW.author_id IS NOT DISTINCT FROM OLD.author_id) '.
			'AND (NEW.author_label IS NULL OR NEW.author_label IS NOT DISTINCT FROM OLD.author_label) '.
			'AND (to_jsonb(NEW) - \'author_id\' - \'author_label\') = (to_jsonb(OLD) - \'author_id\' - \'author_label\') THEN '.
			'RETURN NEW; '.
			'END IF; '.
			'IF NEW.site_id <> OLD.site_id AND (to_jsonb(NEW) - \'site_id\') = (to_jsonb(OLD) - \'site_id\') THEN '.
			'SELECT site_id INTO identity_site FROM {identity} WHERE id = NEW.target_id; '.
			'IF identity_site IS NOT NULL AND identity_site = NEW.site_id THEN RETURN NEW; END IF; '.
			'END IF; '.
			'RAISE EXCEPTION \'content revisions are immutable\' USING ERRCODE = \'integrity_constraint_violation\'; '.
			'END $iikiti$',
			$replacements,
		));

		// Never RETURN NULL here: it would make the ON DELETE CASCADE from object_identity fail silently/with an RI error.
		$this->addSql(strtr(
			'CREATE FUNCTION '.$deleteFunction.'() RETURNS TRIGGER LANGUAGE plpgsql AS $iikiti$ '.
			'DECLARE identity_site BIGINT; '.
			'BEGIN '.
			'IF OLD.kind = \'autosave\' THEN RETURN OLD; END IF; '.
			'SELECT site_id INTO identity_site FROM {identity} WHERE id = OLD.target_id; '.
			'IF NOT FOUND THEN RETURN OLD; END IF; '.
			'IF identity_site <> OLD.site_id THEN RETURN OLD; END IF; '.
			'RAISE EXCEPTION \'content revisions are immutable and cannot be deleted\' USING ERRCODE = \'integrity_constraint_violation\'; '.
			'END $iikiti$',
			$replacements,
		));

		$this->addSql(sprintf('CREATE TRIGGER iikiti_content_revisions_before_insert BEFORE INSERT ON %s FOR EACH ROW EXECUTE FUNCTION %s()', $revisions, $insertFunction));
		$this->addSql(sprintf('CREATE TRIGGER iikiti_content_revisions_before_update BEFORE UPDATE ON %s FOR EACH ROW EXECUTE FUNCTION %s()', $revisions, $updateFunction));
		$this->addSql(sprintf('CREATE TRIGGER iikiti_content_revisions_before_delete BEFORE DELETE ON %s FOR EACH ROW EXECUTE FUNCTION %s()', $revisions, $deleteFunction));
	}

	private static function quarterStart(\DateTimeImmutable $date): \DateTimeImmutable
	{
		$month = intdiv((int) $date->format('n') - 1, 3) * 3 + 1;

		return $date->setDate((int) $date->format('Y'), $month, 1)->setTime(0, 0);
	}

	private function schemaName(): string
	{
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!is_string($schema) || '' === $schema) {
			$schema = (string) $this->connection->fetchOne('SELECT current_schema()');
		}
		if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)) {
			throw new \RuntimeException('DB_SCHEMA must be a simple PostgreSQL schema identifier for content revision partitioning.');
		}

		return $schema;
	}

	private function table(string $name): string
	{
		return $this->connection->quoteSingleIdentifier($this->schemaName).'.'.$this->connection->quoteSingleIdentifier($name);
	}
}
