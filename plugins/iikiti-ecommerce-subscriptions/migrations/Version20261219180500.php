<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261219180500 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add subscription dunning schedules, steps, attempts ledger, card-update tokens, and dunning state columns.';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_subscription_dunning_schedules (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					name VARCHAR(128) NOT NULL,
					is_default BOOLEAN NOT NULL DEFAULT FALSE,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					grace_period_hours INTEGER NOT NULL DEFAULT 336,
					exhaustion_action VARCHAR(16) NOT NULL DEFAULT 'expire',
					hard_decline_policy VARCHAR(32) NOT NULL DEFAULT 'skip_retries_keep_grace',
					smart_retry_enabled BOOLEAN NOT NULL DEFAULT TRUE,
					quiet_hours_start SMALLINT DEFAULT NULL,
					quiet_hours_end SMALLINT DEFAULT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_dunning_sched_site ON %s.ecommerce_subscription_dunning_schedules (site_id)', $qSchema));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_dunning_sched_site_default ON %s.ecommerce_subscription_dunning_schedules (site_id) WHERE is_default = TRUE', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_subscription_dunning_steps (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					schedule_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_subscription_dunning_schedules(id) ON DELETE CASCADE,
					step_number SMALLINT NOT NULL,
					delay_hours INTEGER NOT NULL,
					email_sender_key VARCHAR(64) DEFAULT NULL,
					subject_override VARCHAR(191) DEFAULT NULL,
					send_card_update_link BOOLEAN NOT NULL DEFAULT TRUE,
					CONSTRAINT uniq_ecom_dunning_step_sched_num UNIQUE (schedule_id, step_number)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_dunning_step_site ON %s.ecommerce_subscription_dunning_steps (site_id)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_subscription_dunning_attempts (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					subscription_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_subscriptions(id) ON DELETE CASCADE,
					cycle_id BIGINT DEFAULT NULL REFERENCES %1$s.ecommerce_subscription_cycles(id) ON DELETE SET NULL,
					attempt_number INTEGER NOT NULL,
					source VARCHAR(24) NOT NULL,
					idempotency_key VARCHAR(128) NOT NULL,
					gateway_code VARCHAR(64) NOT NULL,
					status VARCHAR(24) NOT NULL DEFAULT 'pending',
					decline_type VARCHAR(16) DEFAULT NULL,
					decline_code VARCHAR(64) DEFAULT NULL,
					failure_message VARCHAR(255) DEFAULT NULL,
					gateway_reference VARCHAR(191) DEFAULT NULL,
					email_sender_key VARCHAR(64) DEFAULT NULL,
					email_sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					attempted_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_dunning_attempt_idem UNIQUE (site_id, idempotency_key)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_dunning_attempt_sub ON %s.ecommerce_subscription_dunning_attempts (subscription_id, attempted_at DESC)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_dunning_attempt_site_status ON %s.ecommerce_subscription_dunning_attempts (site_id, status, attempted_at DESC)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_dunning_attempt_cycle ON %s.ecommerce_subscription_dunning_attempts (cycle_id) WHERE cycle_id IS NOT NULL', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_subscription_card_update_tokens (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					subscription_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_subscriptions(id) ON DELETE CASCADE,
					user_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					token_hash CHAR(64) NOT NULL,
					hosted_session_id VARCHAR(191) DEFAULT NULL,
					expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_sub_card_tok_hash UNIQUE (token_hash)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_card_tok_sub ON %s.ecommerce_subscription_card_update_tokens (subscription_id, expires_at)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_card_tok_user ON %s.ecommerce_subscription_card_update_tokens (user_id)', $qSchema));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_sub_card_tok_session ON %s.ecommerce_subscription_card_update_tokens (site_id, hosted_session_id) WHERE hosted_session_id IS NOT NULL', $qSchema));

		$this->addSql(sprintf('ALTER TABLE %1$s.ecommerce_subscription_plans ADD COLUMN IF NOT EXISTS dunning_schedule_id BIGINT DEFAULT NULL REFERENCES %1$s.ecommerce_subscription_dunning_schedules(id) ON DELETE SET NULL', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_plan_dunning_sched ON %s.ecommerce_subscription_plans (dunning_schedule_id)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				ALTER TABLE %1$s.ecommerce_subscriptions
					ADD COLUMN IF NOT EXISTS dunning_schedule_id BIGINT DEFAULT NULL REFERENCES %1$s.ecommerce_subscription_dunning_schedules(id) ON DELETE SET NULL,
					ADD COLUMN IF NOT EXISTS dunning_status VARCHAR(32) NOT NULL DEFAULT 'none',
					ADD COLUMN IF NOT EXISTS dunning_started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					ADD COLUMN IF NOT EXISTS next_retry_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					ADD COLUMN IF NOT EXISTS grace_period_ends_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					ADD COLUMN IF NOT EXISTS last_payment_attempt_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					ADD COLUMN IF NOT EXISTS last_failure_type VARCHAR(16) DEFAULT NULL,
					ADD COLUMN IF NOT EXISTS last_failure_code VARCHAR(64) DEFAULT NULL,
					ADD COLUMN IF NOT EXISTS last_failure_message VARCHAR(255) DEFAULT NULL,
					ADD COLUMN IF NOT EXISTS active_cycle_id BIGINT DEFAULT NULL REFERENCES %1$s.ecommerce_subscription_cycles(id) ON DELETE SET NULL
			SQL, $qSchema));
		$this->addSql(sprintf("CREATE INDEX IF NOT EXISTS idx_ecom_sub_dunning_due ON %s.ecommerce_subscriptions (state, dunning_status, next_retry_at) WHERE state = 'past_due' AND dunning_status = 'in_progress'", $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_grace ON %s.ecommerce_subscriptions (site_id, user_id, state, grace_period_ends_at)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_active_cycle ON %s.ecommerce_subscriptions (active_cycle_id) WHERE active_cycle_id IS NOT NULL', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_sub_active_cycle', $qSchema));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_sub_grace', $qSchema));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_sub_dunning_due', $qSchema));
		$this->addSql(sprintf(<<<'SQL'
				ALTER TABLE %1$s.ecommerce_subscriptions
					DROP COLUMN IF EXISTS active_cycle_id,
					DROP COLUMN IF EXISTS last_failure_message,
					DROP COLUMN IF EXISTS last_failure_code,
					DROP COLUMN IF EXISTS last_failure_type,
					DROP COLUMN IF EXISTS last_payment_attempt_at,
					DROP COLUMN IF EXISTS grace_period_ends_at,
					DROP COLUMN IF EXISTS next_retry_at,
					DROP COLUMN IF EXISTS dunning_started_at,
					DROP COLUMN IF EXISTS dunning_status,
					DROP COLUMN IF EXISTS dunning_schedule_id
			SQL, $qSchema));

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_sub_plan_dunning_sched', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.ecommerce_subscription_plans DROP COLUMN IF EXISTS dunning_schedule_id', $qSchema));

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_subscription_card_update_tokens', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_subscription_dunning_attempts', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_subscription_dunning_steps', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_subscription_dunning_schedules', $qSchema));
	}
}
