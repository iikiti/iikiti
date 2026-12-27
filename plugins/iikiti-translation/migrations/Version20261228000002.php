<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228000002 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add unique idempotency index on translation_external_syncs (site_id, connector_key, external_ref).';
	}

	public function up(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$syncs = $s.'.'.$this->connection->quoteSingleIdentifier('translation_external_syncs');
		$this->addSql(sprintf(
			'CREATE UNIQUE INDEX IF NOT EXISTS uniq_translation_syncs_site_connector_ref ON %s (site_id, connector_key, external_ref)',
			$syncs,
		));
	}

	public function down(Schema $schema): void
	{
		$s = $this->resolveSchema();
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.%s', $s, $this->connection->quoteSingleIdentifier('uniq_translation_syncs_site_connector_ref')));
	}

	private function resolveSchema(): string
	{
		$schemaName = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!is_string($schemaName) || '' === $schemaName || 1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schemaName)) {
			throw new \RuntimeException('DB_SCHEMA must be configured as a simple PostgreSQL schema identifier.');
		}

		return $this->connection->quoteSingleIdentifier($schemaName);
	}
}
