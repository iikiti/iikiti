<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds `action_type`, `target_route`, and `controller_params` to `redirect_rules`
 * to support internal Symfony route controller dispatch alongside HTTP redirects.
 */
final class Version20261205020000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add action_type, target_route, and controller_params columns and updated check constraints to redirect_rules.';
	}

	public function up(Schema $schema): void
	{
		$rulesTable = $this->table('redirect_rules');

		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS action_type VARCHAR(16) NOT NULL DEFAULT \'redirect\'', $rulesTable));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS target_route VARCHAR(255) DEFAULT NULL', $rulesTable));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS controller_params JSONB DEFAULT NULL', $rulesTable));

		$this->addSql(sprintf('ALTER TABLE %s DROP CONSTRAINT IF EXISTS chk_redirect_rules_action_type', $rulesTable));
		$this->addSql(sprintf('ALTER TABLE %s DROP CONSTRAINT IF EXISTS chk_redirect_rules_status_code', $rulesTable));
		$this->addSql(sprintf('ALTER TABLE %s DROP CONSTRAINT IF EXISTS chk_redirect_rules_target_status', $rulesTable));

		$this->addSql(sprintf(
			'ALTER TABLE %s ADD CONSTRAINT chk_redirect_rules_action_type CHECK (action_type IN (\'redirect\', \'controller\'))',
			$rulesTable,
		));
		$this->addSql(sprintf(
			'ALTER TABLE %s ADD CONSTRAINT chk_redirect_rules_status_code CHECK (status_code IN (200, 301, 302, 410))',
			$rulesTable,
		));
		$this->addSql(sprintf(
			'ALTER TABLE %s ADD CONSTRAINT chk_redirect_rules_target_status CHECK (
				(action_type = \'controller\' AND status_code = 200 AND target_route IS NOT NULL AND target_route <> \'\' AND target_url IS NULL)
				OR (action_type = \'redirect\' AND target_route IS NULL AND (
					(status_code = 410 AND target_url IS NULL)
					OR (status_code IN (301, 302) AND target_url IS NOT NULL AND target_url <> \'\')
				))
			)',
			$rulesTable,
		));
	}

	public function down(Schema $schema): void
	{
		$rulesTable = $this->table('redirect_rules');

		$this->addSql(sprintf('DELETE FROM %s WHERE action_type = \'controller\'', $rulesTable));
		$this->addSql(sprintf('ALTER TABLE %s DROP CONSTRAINT IF EXISTS chk_redirect_rules_target_status', $rulesTable));
		$this->addSql(sprintf('ALTER TABLE %s DROP CONSTRAINT IF EXISTS chk_redirect_rules_status_code', $rulesTable));
		$this->addSql(sprintf('ALTER TABLE %s DROP CONSTRAINT IF EXISTS chk_redirect_rules_action_type', $rulesTable));

		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS controller_params', $rulesTable));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS target_route', $rulesTable));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS action_type', $rulesTable));

		$this->addSql(sprintf(
			'ALTER TABLE %s ADD CONSTRAINT chk_redirect_rules_status_code CHECK (status_code IN (301, 302, 410))',
			$rulesTable,
		));
		$this->addSql(sprintf(
			'ALTER TABLE %s ADD CONSTRAINT chk_redirect_rules_target_status CHECK (
				(status_code = 410 AND target_url IS NULL)
				OR (status_code IN (301, 302) AND target_url IS NOT NULL AND target_url <> \'\')
			)',
			$rulesTable,
		));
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
