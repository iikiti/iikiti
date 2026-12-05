<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206030000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-forms tables: form_definitions, form_site_settings, notification/webhook/integration rules & assignments, submissions, attachments, notes, and delivery logs.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-forms migration requires PostgreSQL.');
		}

		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'slug VARCHAR(120) NOT NULL, '.
			'title VARCHAR(200) NOT NULL, '.
			'description TEXT DEFAULT NULL, '.
			'form_type VARCHAR(24) NOT NULL DEFAULT \'standard\', '.
			'status VARCHAR(24) NOT NULL DEFAULT \'active\', '.
			'fields_schema JSONB NOT NULL DEFAULT \'[]\'::jsonb, '.
			'type_config JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'a11y_config JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'confirmation_config JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'spam_config JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'upload_config JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'retention_config JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'object_mappings JSONB NOT NULL DEFAULT \'[]\'::jsonb, '.
			'capture_workflow_key VARCHAR(128) DEFAULT NULL, '.
			'created_by BIGINT DEFAULT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_form_def_site_slug UNIQUE (site_id, slug)'.
			')',
			$q('form_definitions'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_form_def_site_status ON %s (site_id, status)', $q('form_definitions')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_form_def_workflow ON %s (site_id, capture_workflow_key)', $q('form_definitions')));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL UNIQUE, '.
			'default_a11y_config JSONB NOT NULL DEFAULT \'{"required_indicator_mode":"asterisk","required_indicator_custom_text":""}\'::jsonb, '.
			'default_retention_config JSONB NOT NULL DEFAULT \'{"mode":"indefinite","spamRetentionDays":30}\'::jsonb, '.
			'default_spam_config JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'default_from_email VARCHAR(320) DEFAULT NULL, '.
			'default_from_name VARCHAR(160) DEFAULT NULL, '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_site_settings'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'scope VARCHAR(16) NOT NULL DEFAULT \'local\', '.
			'owner_form_id BIGINT DEFAULT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'name VARCHAR(160) NOT NULL, '.
			'kind VARCHAR(24) NOT NULL DEFAULT \'admin_alert\', '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'auto_assign_new_forms BOOLEAN NOT NULL DEFAULT FALSE, '.
			'trigger_events JSONB NOT NULL DEFAULT \'["submitted"]\'::jsonb, '.
			'recipients JSONB NOT NULL DEFAULT \'[]\'::jsonb, '.
			'recipient_field VARCHAR(120) DEFAULT NULL, '.
			'reply_to_field VARCHAR(120) DEFAULT NULL, '.
			'subject VARCHAR(255) NOT NULL DEFAULT \'New submission: {{ form_title }}\', '.
			'format VARCHAR(16) NOT NULL DEFAULT \'both\', '.
			'template_key VARCHAR(128) NOT NULL DEFAULT \'core:basic\', '.
			'html_body TEXT DEFAULT NULL, '.
			'text_body TEXT DEFAULT NULL, '.
			'blocked_fields JSONB NOT NULL DEFAULT \'[]\'::jsonb, '.
			'additional_fields JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_notification_rules'),
			$q('form_definitions'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fnr_site_scope ON %s (site_id, scope, auto_assign_new_forms)', $q('form_notification_rules')));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'form_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'rule_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'overrides JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_fna_form_rule UNIQUE (form_id, rule_id)'.
			')',
			$q('form_notification_assignments'),
			$q('form_definitions'),
			$q('form_notification_rules'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'scope VARCHAR(16) NOT NULL DEFAULT \'form\', '.
			'form_id BIGINT DEFAULT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'webhook_subscription_id BIGINT NOT NULL, '.
			'parent_binding_id BIGINT DEFAULT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'auto_assign_new_forms BOOLEAN NOT NULL DEFAULT FALSE, '.
			'trigger_events JSONB NOT NULL DEFAULT \'["form.submission.created"]\'::jsonb, '.
			'overrides JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_webhook_bindings'),
			$q('form_definitions'),
			$q('form_webhook_bindings'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fwb_site_scope ON %s (site_id, scope, auto_assign_new_forms)', $q('form_webhook_bindings')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fwb_form_sub ON %s (form_id, webhook_subscription_id)', $q('form_webhook_bindings')));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'scope VARCHAR(16) NOT NULL DEFAULT \'local\', '.
			'owner_form_id BIGINT DEFAULT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'provider_key VARCHAR(64) NOT NULL, '.
			'connected_account_id BIGINT DEFAULT NULL, '.
			'name VARCHAR(160) NOT NULL, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'auto_assign_new_forms BOOLEAN NOT NULL DEFAULT FALSE, '.
			'trigger_events JSONB NOT NULL DEFAULT \'["submitted"]\'::jsonb, '.
			'config JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'field_mapping JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_integration_rules'),
			$q('form_definitions'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'form_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'rule_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'enabled BOOLEAN NOT NULL DEFAULT TRUE, '.
			'overrides JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_fia_form_rule UNIQUE (form_id, rule_id)'.
			')',
			$q('form_integration_assignments'),
			$q('form_definitions'),
			$q('form_integration_rules'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'form_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'form_slug VARCHAR(120) NOT NULL, '.
			'submission_uuid VARCHAR(40) NOT NULL UNIQUE, '.
			'source VARCHAR(24) NOT NULL DEFAULT \'block\', '.
			'status VARCHAR(24) NOT NULL DEFAULT \'new\', '.
			'payload JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'meta_json JSONB NOT NULL DEFAULT \'{}\'::jsonb, '.
			'search_text TEXT NOT NULL DEFAULT \'\', '.
			'spam_score SMALLINT NOT NULL DEFAULT 0, '.
			'spam_signals JSONB NOT NULL DEFAULT \'[]\'::jsonb, '.
			'content_hash VARCHAR(64) DEFAULT NULL, '.
			'ip_hash VARCHAR(64) DEFAULT NULL, '.
			'user_agent VARCHAR(512) DEFAULT NULL, '.
			'referer_url VARCHAR(2048) DEFAULT NULL, '.
			'page_url VARCHAR(2048) DEFAULT NULL, '.
			'locale VARCHAR(32) DEFAULT NULL, '.
			'submitter_user_id BIGINT DEFAULT NULL, '.
			'anonymized_at TIMESTAMPTZ DEFAULT NULL, '.
			'read_at TIMESTAMPTZ DEFAULT NULL, '.
			'read_by BIGINT DEFAULT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_submissions'),
			$q('form_definitions'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fs_site_form_status ON %s (site_id, form_id, status, created_at DESC)', $q('form_submissions')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fs_site_status ON %s (site_id, status, created_at DESC)', $q('form_submissions')));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fs_content_hash ON %s (site_id, content_hash, created_at DESC)', $q('form_submissions')));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'submission_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'field_name VARCHAR(120) NOT NULL, '.
			'original_filename VARCHAR(255) NOT NULL, '.
			'mime_type VARCHAR(127) NOT NULL, '.
			'size_bytes BIGINT NOT NULL, '.
			'sha256 VARCHAR(64) NOT NULL, '.
			'storage_key VARCHAR(255) NOT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_submission_attachments'),
			$q('form_submissions'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fsa_submission ON %s (submission_id)', $q('form_submission_attachments')));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'submission_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'author_id BIGINT DEFAULT NULL, '.
			'author_name VARCHAR(160) NOT NULL, '.
			'body TEXT NOT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_submission_notes'),
			$q('form_submissions'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'submission_id BIGINT DEFAULT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'rule_id BIGINT DEFAULT NULL, '.
			'kind VARCHAR(24) NOT NULL, '.
			'recipient_email VARCHAR(320) NOT NULL, '.
			'subject VARCHAR(255) NOT NULL, '.
			'status VARCHAR(24) NOT NULL DEFAULT \'queued\', '.
			'attempts SMALLINT NOT NULL DEFAULT 0, '.
			'last_error VARCHAR(500) DEFAULT NULL, '.
			'sent_at TIMESTAMPTZ DEFAULT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_notification_deliveries'),
			$q('form_submissions'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fnd_submission ON %s (submission_id)', $q('form_notification_deliveries')));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'submission_id BIGINT DEFAULT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'rule_id BIGINT DEFAULT NULL, '.
			'provider_key VARCHAR(64) NOT NULL, '.
			'status VARCHAR(24) NOT NULL DEFAULT \'queued\', '.
			'status_code SMALLINT DEFAULT NULL, '.
			'attempts SMALLINT NOT NULL DEFAULT 0, '.
			'last_error VARCHAR(500) DEFAULT NULL, '.
			'delivered_at TIMESTAMPTZ DEFAULT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()'.
			')',
			$q('form_integration_deliveries'),
			$q('form_submissions'),
		));
	}

	public function down(Schema $schema): void
	{
		$s = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;
		foreach ([
			'form_integration_deliveries',
			'form_notification_deliveries',
			'form_submission_notes',
			'form_submission_attachments',
			'form_submissions',
			'form_integration_assignments',
			'form_integration_rules',
			'form_webhook_bindings',
			'form_notification_assignments',
			'form_notification_rules',
			'form_site_settings',
			'form_definitions',
		] as $table) {
			$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q($table)));
		}
	}
}
