<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206151000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create iikiti-ecommerce-subscriptions tables (plans, subscriptions, invoice cycles, metered usage records).';
	}

	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_subscription_plans (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					variant_id BIGINT NOT NULL,
					interval_unit VARCHAR(16) NOT NULL DEFAULT 'month',
					interval_count INTEGER NOT NULL DEFAULT 1,
					trial_days INTEGER NOT NULL DEFAULT 0,
					billing_mode VARCHAR(16) NOT NULL DEFAULT 'licensed',
					usage_aggregation VARCHAR(32) NOT NULL DEFAULT 'sum',
					grant_user_group_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE SET NULL,
					price_minor BIGINT NOT NULL,
					currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
					enabled BOOLEAN NOT NULL DEFAULT TRUE
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_plan_group ON %s.ecommerce_subscription_plans (grant_user_group_id)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_plan_site_variant ON %s.ecommerce_subscription_plans (site_id, variant_id)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_subscriptions (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					user_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE RESTRICT,
					plan_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_subscription_plans(id) ON DELETE RESTRICT,
					gateway_code VARCHAR(64) NOT NULL,
					external_subscription_id VARCHAR(191) DEFAULT NULL,
					payment_method_token_ref VARCHAR(191) DEFAULT NULL,
					state VARCHAR(32) NOT NULL DEFAULT 'incomplete',
					current_period_start TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					current_period_end TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					cancel_at_period_end BOOLEAN NOT NULL DEFAULT FALSE,
					dunning_attempt_count INTEGER NOT NULL DEFAULT 0
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_site_user ON %s.ecommerce_subscriptions (site_id, user_id)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_user ON %s.ecommerce_subscriptions (user_id)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_plan ON %s.ecommerce_subscriptions (plan_id)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_renewal ON %s.ecommerce_subscriptions (state, current_period_end)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_gateway_ext ON %s.ecommerce_subscriptions (gateway_code, external_subscription_id) WHERE external_subscription_id IS NOT NULL', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_subscription_cycles (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					subscription_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_subscriptions(id) ON DELETE CASCADE,
					period_start TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					period_end TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					idempotency_key VARCHAR(128) NOT NULL,
					order_id BIGINT DEFAULT NULL,
					status VARCHAR(32) NOT NULL DEFAULT 'pending',
					CONSTRAINT uniq_ecom_sub_cycle_period UNIQUE (site_id, subscription_id, period_start, period_end),
					CONSTRAINT uniq_ecom_sub_cycle_idempotency UNIQUE (site_id, idempotency_key)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_cycle_sub ON %s.ecommerce_subscription_cycles (subscription_id)', $qSchema));

		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_subscription_usage_records (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					subscription_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_subscriptions(id) ON DELETE CASCADE,
					idempotency_key VARCHAR(128) NOT NULL,
					quantity BIGINT NOT NULL CHECK (quantity >= 0),
					recorded_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_sub_usage_idempotency UNIQUE (site_id, subscription_id, idempotency_key)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_sub_usage_sub_time ON %s.ecommerce_subscription_usage_records (subscription_id, recorded_at)', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_subscription_usage_records', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_subscription_cycles', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_subscriptions', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_subscription_plans', $qSchema));
	}
}
