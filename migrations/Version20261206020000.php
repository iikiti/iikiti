<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206020000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add ConnectedAccount STI columns on objects (refreshing object_lookup) and create connected_account_site_links and connected_account_usages tables.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Connected Accounts migration requires PostgreSQL.');
		}

		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedTable($schemaName, 'objects');
		$identity = $this->qualifiedTable($schemaName, 'object_identity');
		$siteLinks = $this->qualifiedTable($schemaName, 'connected_account_site_links');
		$usages = $this->qualifiedTable($schemaName, 'connected_account_usages');

		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS connected_account_provider VARCHAR(64) DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS connected_account_status VARCHAR(24) DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS connected_account_external_id VARCHAR(255) DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS connected_account_label VARCHAR(160) DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS connected_account_scopes JSONB DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS connected_account_metadata JSONB DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS connected_account_token_expires_at TIMESTAMPTZ DEFAULT NULL', $objects));

		$columns = array_values(array_unique([
			...$viewBuilder->fetchObjectColumns($this->connection, $schemaName),
			'connected_account_provider',
			'connected_account_status',
			'connected_account_external_id',
			'connected_account_label',
			'connected_account_scopes',
			'connected_account_metadata',
			'connected_account_token_expires_at',
		]));
		foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns) as $sql) {
			$this->addSql($sql);
		}

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'account_id BIGINT NOT NULL, '.
			'site_id BIGINT NOT NULL, '.
			'resource_type VARCHAR(64) NOT NULL, '.
			'resource_id VARCHAR(255) NOT NULL, '.
			'resource_label VARCHAR(200) NOT NULL, '.
			'resource_metadata JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'inject_head_tag BOOLEAN NOT NULL DEFAULT FALSE, '.
			'head_tag_options JSONB NOT NULL DEFAULT \'{"requireConsent":true,"consentCategory":"analytics"}\'::jsonb, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT fk_casl_account FOREIGN KEY (account_id) REFERENCES %s (id) ON DELETE CASCADE, '.
			'CONSTRAINT fk_casl_site FOREIGN KEY (site_id) REFERENCES %s (id) ON DELETE CASCADE, '.
			'CONSTRAINT uq_casl_site_account_resource UNIQUE (site_id, account_id, resource_type, resource_id)'.
			')',
			$siteLinks,
			$identity,
			$identity,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_casl_site_head ON %s (site_id, enabled, inject_head_tag)', $siteLinks));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'account_id BIGINT NOT NULL, '.
			'site_link_id BIGINT DEFAULT NULL, '.
			'site_id BIGINT NOT NULL, '.
			'consumer_plugin VARCHAR(80) NOT NULL, '.
			'consumer_type VARCHAR(64) NOT NULL, '.
			'consumer_id VARCHAR(128) NOT NULL, '.
			'consumer_label VARCHAR(200) NOT NULL, '.
			'purpose VARCHAR(255) NOT NULL, '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT fk_cau_account FOREIGN KEY (account_id) REFERENCES %s (id) ON DELETE CASCADE, '.
			'CONSTRAINT fk_cau_site_link FOREIGN KEY (site_link_id) REFERENCES %s (id) ON DELETE CASCADE, '.
			'CONSTRAINT uq_cau_consumer UNIQUE (account_id, consumer_plugin, consumer_type, consumer_id)'.
			')',
			$usages,
			$identity,
			$siteLinks,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_cau_site ON %s (site_id, consumer_plugin)', $usages));
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedTable($schemaName, 'objects');

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedTable($schemaName, 'connected_account_usages')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedTable($schemaName, 'connected_account_site_links')));

		$dropColumns = [
			'connected_account_provider',
			'connected_account_status',
			'connected_account_external_id',
			'connected_account_label',
			'connected_account_scopes',
			'connected_account_metadata',
			'connected_account_token_expires_at',
		];
		foreach ($dropColumns as $col) {
			$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS %s', $objects, $col));
		}

		$remaining = array_values(array_diff($viewBuilder->fetchObjectColumns($this->connection, $schemaName), $dropColumns));
		foreach ($viewBuilder->buildRefreshSql($schemaName, $remaining) as $sql) {
			$this->addSql($sql);
		}
	}

	private function qualifiedTable(string $schemaName, string $tableName): string
	{
		return '' !== $schemaName ? $schemaName.'.'.$tableName : $tableName;
	}
}
