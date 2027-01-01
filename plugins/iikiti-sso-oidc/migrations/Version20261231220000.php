<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231220000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Default sso_providers.mfa_bypass_mode to never and downgrade existing when_idp_asserts_mfa rows with empty trusted_idp_mfa_values.';
	}

	public function up(Schema $schema): void
	{
		$providersTable = $this->table('sso_providers');
		$this->addSql(sprintf("ALTER TABLE %s ALTER COLUMN mfa_bypass_mode SET DEFAULT 'never'", $providersTable));
		$this->addSql(sprintf(
			"UPDATE %s SET mfa_bypass_mode = 'never' WHERE mfa_bypass_mode = 'when_idp_asserts_mfa' AND (trusted_idp_mfa_values IS NULL OR trusted_idp_mfa_values = '[]'::jsonb)",
			$providersTable,
		));
	}

	public function down(Schema $schema): void
	{
		$providersTable = $this->table('sso_providers');
		$this->addSql(sprintf("ALTER TABLE %s ALTER COLUMN mfa_bypass_mode SET DEFAULT 'when_idp_asserts_mfa'", $providersTable));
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
