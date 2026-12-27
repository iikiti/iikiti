<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261227000001 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add submission_mode column and (site_id, submission_mode) index to form_definitions to delineate standard forms from content intake forms.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-forms migration requires PostgreSQL.');
		}

		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			"ALTER TABLE %s ADD COLUMN IF NOT EXISTS submission_mode VARCHAR(24) NOT NULL DEFAULT 'standard'",
			$q('form_definitions'),
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_form_definitions_site_mode ON %s (site_id, submission_mode)',
			$q('form_definitions'),
		));
	}

	public function down(Schema $schema): void
	{
		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $q('idx_form_definitions_site_mode')));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS submission_mode', $q('form_definitions')));
	}
}
