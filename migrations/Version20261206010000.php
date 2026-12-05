<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206010000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add normalized user_group_memberships, section access tables, and audit_log_entries site_id/export indexes for Intranet features.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Intranet features migration requires PostgreSQL.');
		}

		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$identity = $this->qualifiedTable($schemaName, 'object_identity');
		$properties = $this->qualifiedTable($schemaName, 'object_properties');
		$memberships = $this->qualifiedTable($schemaName, 'user_group_memberships');
		$rules = $this->qualifiedTable($schemaName, 'section_access_rules');
		$ruleGroups = $this->qualifiedTable($schemaName, 'section_access_rule_groups');
		$effective = $this->qualifiedTable($schemaName, 'section_effective_access');
		$effectiveGroups = $this->qualifiedTable($schemaName, 'section_effective_access_groups');
		$audit = $this->qualifiedTable($schemaName, 'audit_log_entries');

		// 1. Normalized user group memberships with provenance (manual vs sso:<provider_id>)
		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'group_id BIGINT NOT NULL, '.
			'user_id BIGINT NOT NULL, '.
			'source_key VARCHAR(64) NOT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'PRIMARY KEY (group_id, user_id, source_key), '.
			'CONSTRAINT fk_ugm_group FOREIGN KEY (group_id) REFERENCES %s (id) ON DELETE CASCADE, '.
			'CONSTRAINT fk_ugm_user FOREIGN KEY (user_id) REFERENCES %s (id) ON DELETE CASCADE'.
			')',
			$memberships,
			$identity,
			$identity,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ugm_user_group ON %s (user_id, group_id)', $memberships));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ugm_source ON %s (source_key)', $memberships));

		// Safe backfill from legacy User EAV `groups` JSON property (verifying both user and group exist in object_identity)
		$this->addSql(sprintf(
			"INSERT INTO %s (group_id, user_id, source_key, created_at)
			SELECT DISTINCT (elem)::BIGINT AS group_id, op.object_id AS user_id, 'manual', NOW()
			FROM %s op
			INNER JOIN %s u_id ON u_id.id = op.object_id
			CROSS JOIN LATERAL jsonb_array_elements_text(
				CASE WHEN jsonb_typeof(op.value::jsonb) = 'array' THEN op.value::jsonb ELSE '[]'::jsonb END
			) AS elem
			INNER JOIN %s g_id ON elem ~ '^[0-9]+$' AND g_id.id = (elem)::BIGINT
			WHERE op.name = 'groups'
			ON CONFLICT (group_id, user_id, source_key) DO NOTHING",
			$memberships,
			$properties,
			$identity,
			$identity,
		));

		// 2. Explicit section/folder access rules
		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'object_id BIGINT PRIMARY KEY, '.
			'object_type VARCHAR(32) NOT NULL, '.
			'site_id BIGINT NOT NULL DEFAULT 0, '.
			'access_mode VARCHAR(24) NOT NULL DEFAULT \'inherit\', '.
			'rule_revision BIGINT NOT NULL DEFAULT 1, '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT fk_sar_object FOREIGN KEY (object_id) REFERENCES %s (id) ON DELETE CASCADE'.
			')',
			$rules,
			$identity,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_sar_site_type ON %s (site_id, object_type)', $rules));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'object_id BIGINT NOT NULL, '.
			'group_id BIGINT NOT NULL, '.
			'PRIMARY KEY (object_id, group_id), '.
			'CONSTRAINT fk_sarg_rule FOREIGN KEY (object_id) REFERENCES %s (object_id) ON DELETE CASCADE, '.
			'CONSTRAINT fk_sarg_group FOREIGN KEY (group_id) REFERENCES %s (id) ON DELETE CASCADE'.
			')',
			$ruleGroups,
			$rules,
			$identity,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_sarg_group ON %s (group_id)', $ruleGroups));

		// 3. Materialized effective access projection for O(1) runtime & SQL Search/Sitemap joins
		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'object_id BIGINT PRIMARY KEY, '.
			'object_type VARCHAR(32) NOT NULL, '.
			'site_id BIGINT NOT NULL DEFAULT 0, '.
			'effective_mode VARCHAR(24) NOT NULL, '.
			'inherited_from_object_id BIGINT DEFAULT NULL, '.
			'effective_revision BIGINT NOT NULL DEFAULT 1, '.
			'CONSTRAINT fk_sea_object FOREIGN KEY (object_id) REFERENCES %s (id) ON DELETE CASCADE, '.
			'CONSTRAINT fk_sea_inherited FOREIGN KEY (inherited_from_object_id) REFERENCES %s (id) ON DELETE SET NULL'.
			')',
			$effective,
			$identity,
			$identity,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_sea_site_type_mode ON %s (site_id, object_type, effective_mode)', $effective));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'object_id BIGINT NOT NULL, '.
			'group_id BIGINT NOT NULL, '.
			'PRIMARY KEY (object_id, group_id), '.
			'CONSTRAINT fk_seag_effective FOREIGN KEY (object_id) REFERENCES %s (object_id) ON DELETE CASCADE, '.
			'CONSTRAINT fk_seag_group FOREIGN KEY (group_id) REFERENCES %s (id) ON DELETE CASCADE'.
			')',
			$effectiveGroups,
			$effective,
			$identity,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_seag_group ON %s (group_id)', $effectiveGroups));

		// 4. Audit log tenant scoping & export performance indexes
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS site_id BIGINT DEFAULT NULL', $audit));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_audit_site_parent_created_id ON %s (site_id, parent_id, created_at DESC, id DESC)', $audit));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_audit_parent_id ON %s (parent_id, id)', $audit));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_audit_action_created ON %s (action, created_at DESC)', $audit));
	}

	public function down(Schema $schema): void
	{
		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$audit = $this->qualifiedTable($schemaName, 'audit_log_entries');

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedTable($schemaName, 'idx_audit_action_created')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedTable($schemaName, 'idx_audit_parent_id')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedTable($schemaName, 'idx_audit_site_parent_created_id')));
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS site_id', $audit));

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedTable($schemaName, 'section_effective_access_groups')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedTable($schemaName, 'section_effective_access')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedTable($schemaName, 'section_access_rule_groups')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedTable($schemaName, 'section_access_rules')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedTable($schemaName, 'user_group_memberships')));
	}

	private function qualifiedTable(string $schemaName, string $tableName): string
	{
		return '' !== $schemaName ? $schemaName.'.'.$tableName : $tableName;
	}
}
