<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206100000 extends AbstractMigration
{
	/** @var list<string> */
	private const COMMENT_COLUMNS = [
		'comment_target_id',
		'comment_target_type',
		'comment_parent_id',
		'comment_root_id',
		'comment_depth',
		'comment_author_name',
		'comment_author_email',
		'comment_author_url',
		'comment_body_html',
		'comment_body_text',
		'comment_ip_hash',
		'comment_spam_score',
		'comment_spam_signals',
		'comment_edited_at',
		'comment_deleted_at',
	];

	public function getDescription(): string
	{
		return 'Add Comment STI columns to objects, refresh object_lookup view, create outbound rule/delivery tables, and seed ROLE_COMMENT_MODERATOR.';
	}

	public function up(Schema $schema): void
	{
		$builder = new ObjectLookupViewBuilder();
		$schemaName = $builder->resolveSchemaName($this->connection);

		$objects = $this->qualifiedName($schemaName, 'objects');
		$roles = $this->qualifiedName($schemaName, 'roles');
		$notifRules = $this->qualifiedName($schemaName, 'comment_notification_rules');
		$notifDeliveries = $this->qualifiedName($schemaName, 'comment_notification_deliveries');
		$integRules = $this->qualifiedName($schemaName, 'comment_integration_rules');
		$integDeliveries = $this->qualifiedName($schemaName, 'comment_integration_deliveries');

		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_target_id BIGINT DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_target_type VARCHAR(128) DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_parent_id BIGINT DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_root_id BIGINT DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_depth SMALLINT DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_author_name VARCHAR(160) DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_author_email VARCHAR(254) DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_author_url VARCHAR(512) DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_body_html TEXT DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_body_text TEXT DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_ip_hash VARCHAR(64) DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_spam_score SMALLINT DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_spam_signals JSONB DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_edited_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL', $objects));
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS comment_deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL', $objects));

		$this->addSql(sprintf("CREATE INDEX IF NOT EXISTS idx_objects_comment_target ON %s (site_id, comment_target_id, publish_state, created_date) WHERE type = 'comment'", $objects));
		$this->addSql(sprintf("CREATE INDEX IF NOT EXISTS idx_objects_comment_root ON %s (site_id, comment_root_id, created_date) WHERE type = 'comment'", $objects));
		$this->addSql(sprintf("CREATE INDEX IF NOT EXISTS idx_objects_comment_email ON %s (site_id, LOWER(comment_author_email), publish_state) WHERE type = 'comment'", $objects));
		$this->addSql(sprintf("CREATE INDEX IF NOT EXISTS idx_objects_comment_creator ON %s (site_id, creator_id, publish_state) WHERE type = 'comment'", $objects));

		// Explicitly append new comment_* columns because queued addSql() DDL has not executed yet.
		$existingColumns = $builder->fetchObjectColumns($this->connection, $schemaName);
		$mergedColumns = array_values(array_unique(array_merge($existingColumns, self::COMMENT_COLUMNS)));
		foreach ($builder->buildRefreshSql($this->connection, $schemaName, $mergedColumns) as $sql) {
			$this->addSql($sql);
		}

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				name VARCHAR(160) NOT NULL,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				trigger_events JSONB NOT NULL DEFAULT '[]'::jsonb,
				recipient_mode VARCHAR(32) NOT NULL DEFAULT 'moderators',
				recipient_emails JSONB NOT NULL DEFAULT '[]'::jsonb,
				subject_template VARCHAR(255) NOT NULL DEFAULT '',
				body_template TEXT NOT NULL DEFAULT '',
				object_types JSONB NOT NULL DEFAULT '[]'::jsonb,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(),
				updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW()
			)",
			$notifRules,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_comment_notif_rules_site ON %s (site_id, enabled)', $notifRules));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				rule_id BIGINT NOT NULL,
				comment_id BIGINT NOT NULL,
				event_type VARCHAR(64) NOT NULL,
				recipient VARCHAR(254) NOT NULL,
				status VARCHAR(32) NOT NULL DEFAULT 'queued',
				attempts INT NOT NULL DEFAULT 0,
				last_error TEXT DEFAULT NULL,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(),
				sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
			)",
			$notifDeliveries,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_comment_notif_deliv_site ON %s (site_id, created_at DESC)', $notifDeliveries));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				name VARCHAR(160) NOT NULL,
				provider_key VARCHAR(64) NOT NULL,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				trigger_events JSONB NOT NULL DEFAULT '[]'::jsonb,
				object_types JSONB NOT NULL DEFAULT '[]'::jsonb,
				config_json JSONB NOT NULL DEFAULT '{}'::jsonb,
				field_mapping JSONB NOT NULL DEFAULT '{}'::jsonb,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(),
				updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW()
			)",
			$integRules,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_comment_integ_rules_site ON %s (site_id, enabled)', $integRules));

		$this->addSql(sprintf(
			"CREATE TABLE IF NOT EXISTS %s (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				rule_id BIGINT NOT NULL,
				comment_id BIGINT NOT NULL,
				event_type VARCHAR(64) NOT NULL,
				provider_key VARCHAR(64) NOT NULL,
				status VARCHAR(32) NOT NULL DEFAULT 'queued',
				attempts INT NOT NULL DEFAULT 0,
				last_error TEXT DEFAULT NULL,
				created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(),
				completed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
			)",
			$integDeliveries,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_comment_integ_deliv_site ON %s (site_id, created_at DESC)', $integDeliveries));

		// Seed ROLE_COMMENT_MODERATOR and grant comment permissions to ROLE_EDITOR & ROLE_ADMIN.
		$this->addSql(sprintf(
			"INSERT INTO %s (name, value, is_default, is_deletable, is_hidden, default_permissions, custom_permissions, created_at, updated_at)
			SELECT
				'Comment Moderator',
				'ROLE_COMMENT_MODERATOR',
				FALSE,
				FALSE,
				FALSE,
				'{\"comment\":[\"read\",\"write\",\"delete\",\"moderate\"]}'::json,
				'{}'::json,
				NOW(),
				NOW()
			WHERE NOT EXISTS (SELECT 1 FROM %s WHERE value = 'ROLE_COMMENT_MODERATOR')",
			$roles,
			$roles,
		));

		$this->addSql(sprintf(
			"UPDATE %s
			SET default_permissions = (jsonb_set(
				COALESCE(default_permissions::jsonb, '{}'::jsonb),
				'{comment}',
				'[\"read\",\"write\",\"delete\",\"moderate\"]'::jsonb,
				true
			))::json
			WHERE value IN ('ROLE_EDITOR', 'ROLE_ADMIN', 'ROLE_SITE_MANAGER')
			  AND NOT jsonb_exists(COALESCE(default_permissions::jsonb, '{}'::jsonb), 'comment')",
			$roles,
		));
	}

	public function down(Schema $schema): void
	{
		$builder = new ObjectLookupViewBuilder();
		$schemaName = $builder->resolveSchemaName($this->connection);
		$objects = $this->qualifiedName($schemaName, 'objects');

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedName($schemaName, 'comment_integration_deliveries')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedName($schemaName, 'comment_integration_rules')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedName($schemaName, 'comment_notification_deliveries')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $this->qualifiedName($schemaName, 'comment_notification_rules')));

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedName($schemaName, 'idx_objects_comment_creator')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedName($schemaName, 'idx_objects_comment_email')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedName($schemaName, 'idx_objects_comment_root')));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s', $this->qualifiedName($schemaName, 'idx_objects_comment_target')));

		$existingColumns = $builder->fetchObjectColumns($this->connection, $schemaName);
		$remainingColumns = array_values(array_diff($existingColumns, self::COMMENT_COLUMNS));
		foreach ($builder->buildRefreshSql($this->connection, $schemaName, $remainingColumns) as $sql) {
			$this->addSql($sql);
		}

		foreach (self::COMMENT_COLUMNS as $col) {
			$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS %s', $objects, $col));
		}
	}

	private function qualifiedName(string $schemaName, string $identifier): string
	{
		return sprintf(
			'%s.%s',
			$this->connection->quoteSingleIdentifier($schemaName),
			$this->connection->quoteSingleIdentifier($identifier),
		);
	}
}
