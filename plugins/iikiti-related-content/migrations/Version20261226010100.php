<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226010100 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create related_term_rules table for category complement (\'goes with\') rules.';
	}

	public function up(Schema $schema): void
	{
		$rules = $this->table('related_term_rules');
		$identity = $this->table('object_identity');

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'source_term_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'target_term_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'position INTEGER NOT NULL DEFAULT 0, '.
			'max_items INTEGER NOT NULL DEFAULT 6, '.
			'is_enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_related_term_rules_pair UNIQUE (site_id, source_term_id, target_term_id)'.
			')',
			$rules,
			$identity,
			$identity,
		));

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_rtr_site_source ON %s (site_id, source_term_id)',
			$rules,
		));
	}

	public function down(Schema $schema): void
	{
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('related_term_rules')));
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
