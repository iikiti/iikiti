<?php

declare(strict_types=1);

namespace iikiti\Extension\Captcha\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206040000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create captcha_site_configs table for iikiti-captcha.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-captcha migration requires PostgreSQL.');
		}
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$table = '' !== $s ? $s.'.captcha_site_configs' : 'captcha_site_configs';

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL UNIQUE, '.
			'enabled BOOLEAN NOT NULL DEFAULT FALSE, '.
			'provider VARCHAR(64) NOT NULL DEFAULT \'turnstile\', '.
			'site_key VARCHAR(255) NOT NULL DEFAULT \'\', '.
			'secret_configured BOOLEAN NOT NULL DEFAULT FALSE, '.
			'provider_options JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'fail_mode VARCHAR(16) NOT NULL DEFAULT \'closed\', '.
			'firewall_strike_on_fail BOOLEAN NOT NULL DEFAULT TRUE, '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$table,
		));
	}

	public function down(Schema $schema): void
	{
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$table = '' !== $s ? $s.'.captcha_site_configs' : 'captcha_site_configs';
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $table));
	}
}
