<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206090000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create akismet_site_configs table for per-site Akismet spam protection settings.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-spam-akismet migration requires PostgreSQL.');
		}

		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL UNIQUE, '.
			'enabled BOOLEAN NOT NULL DEFAULT FALSE, '.
			'blog_url VARCHAR(512) DEFAULT NULL, '.
			'fail_mode VARCHAR(16) NOT NULL DEFAULT \'open\', '.
			'send_feedback BOOLEAN NOT NULL DEFAULT TRUE, '.
			'firewall_strike_on_fail BOOLEAN NOT NULL DEFAULT TRUE, '.
			'test_mode BOOLEAN NOT NULL DEFAULT FALSE, '.
			'last_verified_at TIMESTAMPTZ DEFAULT NULL, '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('akismet_site_configs'),
		));
	}

	public function down(Schema $schema): void
	{
		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('akismet_site_configs')));
	}
}
