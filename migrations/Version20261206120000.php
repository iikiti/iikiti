<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206120000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add composite index on audit_log_entries (parent_id, action) for sub-event filtering';
	}

	public function up(Schema $schema): void
	{
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_audit_parent_action ON audit_log_entries (parent_id, action)');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('DROP INDEX IF EXISTS idx_audit_parent_action');
	}
}
