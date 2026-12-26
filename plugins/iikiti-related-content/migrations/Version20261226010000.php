<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates `related_content_links` and `related_suggestions` tables for the
 * `iikiti-related-content` foundation plugin.
 */
final class Version20261226010000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create related_content_links and related_suggestions tables for iikiti-related-content.';
	}

	public function up(Schema $schema): void
	{
		$links = $this->table('related_content_links');
		$suggestions = $this->table('related_suggestions');
		$identity = $this->table('object_identity');

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'source_object_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'target_object_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'relation_kind VARCHAR(16) NOT NULL, '.
			'position INTEGER NOT NULL DEFAULT 0, '.
			'created_by BIGINT NULL, '.
			'created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_related_content_links_triple UNIQUE (source_object_id, target_object_id, relation_kind)'.
			')',
			$links,
			$identity,
			$identity,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_rcl_lookup ON %s (site_id, source_object_id, relation_kind, position)',
			$links,
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_rcl_target ON %s (target_object_id)',
			$links,
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'source_object_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'target_object_id BIGINT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'source_term_id BIGINT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'target_term_id BIGINT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'relation_kind VARCHAR(16) NOT NULL, '.
			'origin VARCHAR(32) NOT NULL DEFAULT \'ai\', '.
			'reason VARCHAR(300) NOT NULL DEFAULT \'\', '.
			'state VARCHAR(16) NOT NULL DEFAULT \'pending\', '.
			'created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(), '.
			'decided_by BIGINT NULL, '.
			'decided_at TIMESTAMP(0) WITHOUT TIME ZONE NULL'.
			')',
			$suggestions,
			$identity,
			$identity,
			$identity,
			$identity,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_rsugg_site_state_source ON %s (site_id, state, source_object_id)',
			$suggestions,
		));
	}

	public function down(Schema $schema): void
	{
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('related_suggestions')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('related_content_links')));
	}

	private function table(string $name): string
	{
		$quotedName = $this->connection->quoteSingleIdentifier($name);
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!is_string($schema) || '' === trim($schema)) {
			return $quotedName;
		}
		$trimmedSchema = trim($schema);
		if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $trimmedSchema)) {
			throw new \InvalidArgumentException(sprintf('Invalid DB_SCHEMA identifier "%s".', $trimmedSchema));
		}

		return $this->connection->quoteSingleIdentifier($trimmedSchema).'.'.$quotedName;
	}
}
