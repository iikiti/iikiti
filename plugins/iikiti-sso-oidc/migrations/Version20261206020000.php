<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206020000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add group_mappings and default_group_ids JSONB columns to sso_providers for IdP group-to-UserGroup sync.';
	}

	public function up(Schema $schema): void
	{
		$providersTable = $this->table('sso_providers');
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS group_mappings JSONB NOT NULL DEFAULT \'[]\'::jsonb', $providersTable));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS default_group_ids JSONB NOT NULL DEFAULT \'[]\'::jsonb', $providersTable));
	}

	public function down(Schema $schema): void
	{
		$providersTable = $this->table('sso_providers');
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS default_group_ids', $providersTable));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS group_mappings', $providersTable));
	}

	private function table(string $name): string
	{
		$quotedName = $this->connection->quoteSingleIdentifier($name);
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!\is_string($schema) || '' === trim($schema)) {
			return $quotedName;
		}
		$trimmedSchema = trim($schema);
		if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $trimmedSchema)) {
			throw new \InvalidArgumentException(sprintf('Invalid DB_SCHEMA identifier "%s".', $trimmedSchema));
		}

		return $this->connection->quoteSingleIdentifier($trimmedSchema).'.'.$quotedName;
	}
}
