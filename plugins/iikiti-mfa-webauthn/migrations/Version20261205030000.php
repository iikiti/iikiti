<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205030000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create webauthn_credentials table for iikiti-mfa-webauthn plugin.';
	}

	public function up(Schema $schema): void
	{
		$credTable = $this->table('webauthn_credentials');
		$objectIdentityTable = $this->table('object_identity');

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				user_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE,
				credential_id_hash CHAR(64) NOT NULL,
				credential_id TEXT NOT NULL,
				public_key_cose TEXT NOT NULL,
				user_handle VARCHAR(128) NOT NULL,
				sign_count BIGINT NOT NULL DEFAULT 0,
				aaguid VARCHAR(36) DEFAULT NULL,
				transports JSONB NOT NULL DEFAULT \'[]\'::jsonb,
				backup_eligible BOOLEAN NOT NULL DEFAULT FALSE,
				backup_state BOOLEAN NOT NULL DEFAULT FALSE,
				label VARCHAR(120) NOT NULL,
				created_at TIMESTAMPTZ NOT NULL,
				last_used_at TIMESTAMPTZ DEFAULT NULL,
				revoked_at TIMESTAMPTZ DEFAULT NULL,
				CONSTRAINT uniq_webauthn_credential_id_hash UNIQUE (credential_id_hash)
			)',
			$credTable,
			$objectIdentityTable,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_webauthn_cred_user ON %s (user_id) WHERE revoked_at IS NULL', $credTable));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_webauthn_cred_handle ON %s (user_handle)', $credTable));
	}

	public function down(Schema $schema): void
	{
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->table('webauthn_credentials')));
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
