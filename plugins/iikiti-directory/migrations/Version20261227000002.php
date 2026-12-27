<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261227000002 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add partial index on directory_submission_links (site_id, submitter_user_id) for DSAR and member lookups.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-directory migration requires PostgreSQL.');
		}

		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_directory_links_site_user ON %s (site_id, submitter_user_id) WHERE submitter_user_id IS NOT NULL',
			$q('directory_submission_links'),
		));
	}

	public function down(Schema $schema): void
	{
		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $q('idx_directory_links_site_user')));
	}
}
