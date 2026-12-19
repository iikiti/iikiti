<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261220010000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create software license policy, license, activation, and Ed25519 signing key tables.';
	}

	public function up(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %1$s.ecommerce_license_policies (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				product_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
				variant_id BIGINT DEFAULT NULL,
				key_prefix VARCHAR(12) NOT NULL DEFAULT \'LIC\',
				max_seats INTEGER DEFAULT NULL,
				activation_mode VARCHAR(32) NOT NULL DEFAULT \'device_fingerprint\',
				validity_days INTEGER DEFAULT NULL,
				offline_lease_ttl_seconds INTEGER NOT NULL DEFAULT 604800,
				allow_customer_deactivation BOOLEAN NOT NULL DEFAULT TRUE,
				include_key_in_email BOOLEAN NOT NULL DEFAULT FALSE,
				subscription_plan_id BIGINT DEFAULT NULL,
				entitlements_json JSONB NOT NULL DEFAULT \'{}\'::jsonb,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				created_at TIMESTAMPTZ NOT NULL,
				updated_at TIMESTAMPTZ NOT NULL
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_lic_pol_site_var ON %s.ecommerce_license_policies (site_id, variant_id) WHERE variant_id IS NOT NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_lic_pol_site_prod ON %s.ecommerce_license_policies (site_id, product_id, enabled)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %1$s.ecommerce_licenses (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				policy_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_license_policies(id) ON DELETE RESTRICT,
				order_id BIGINT DEFAULT NULL,
				order_item_id BIGINT DEFAULT NULL,
				sequence_index INTEGER NOT NULL DEFAULT 0,
				subscription_id BIGINT DEFAULT NULL,
				user_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE SET NULL,
				customer_email VARCHAR(191) NOT NULL,
				key_hash VARCHAR(64) NOT NULL,
				hash_key_id VARCHAR(64) NOT NULL,
				encryption_key_id VARCHAR(64) NOT NULL,
				key_ciphertext TEXT NOT NULL,
				key_last4 VARCHAR(4) NOT NULL,
				state VARCHAR(24) NOT NULL DEFAULT \'active\',
				max_seats INTEGER DEFAULT NULL,
				active_seats_count INTEGER NOT NULL DEFAULT 0,
				expires_at TIMESTAMPTZ DEFAULT NULL,
				grace_until TIMESTAMPTZ DEFAULT NULL,
				entitlements_json JSONB NOT NULL DEFAULT \'{}\'::jsonb,
				metadata_json JSONB NOT NULL DEFAULT \'{}\'::jsonb,
				issued_at TIMESTAMPTZ NOT NULL,
				revoked_at TIMESTAMPTZ DEFAULT NULL,
				revocation_reason VARCHAR(255) DEFAULT NULL,
				updated_at TIMESTAMPTZ NOT NULL,
				CONSTRAINT uniq_ecom_lic_site_key_hash UNIQUE (site_id, key_hash)
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_lic_order_idem ON %s.ecommerce_licenses (site_id, order_id, order_item_id, sequence_index) WHERE order_id IS NOT NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_lic_site_user_state ON %s.ecommerce_licenses (site_id, user_id, state)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_lic_site_sub ON %s.ecommerce_licenses (site_id, subscription_id) WHERE subscription_id IS NOT NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_lic_state_expires ON %s.ecommerce_licenses (state, expires_at) WHERE expires_at IS NOT NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_lic_site_email ON %s.ecommerce_licenses (site_id, customer_email)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %1$s.ecommerce_license_activations (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				license_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_licenses(id) ON DELETE CASCADE,
				machine_fingerprint_hash VARCHAR(64) NOT NULL,
				device_label VARCHAR(120) NOT NULL DEFAULT \'\',
				ip_hash VARCHAR(64) DEFAULT NULL,
				user_agent VARCHAR(255) DEFAULT NULL,
				activated_at TIMESTAMPTZ NOT NULL,
				last_heartbeat_at TIMESTAMPTZ NOT NULL,
				deactivated_at TIMESTAMPTZ DEFAULT NULL,
				deactivated_by VARCHAR(24) DEFAULT NULL
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_lic_act_active ON %s.ecommerce_license_activations (license_id, machine_fingerprint_hash) WHERE deactivated_at IS NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_lic_act_site_lic ON %s.ecommerce_license_activations (site_id, license_id, deactivated_at)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %1$s.ecommerce_license_signing_keys (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				kid VARCHAR(32) NOT NULL,
				public_key_b64 VARCHAR(128) NOT NULL,
				encryption_key_id VARCHAR(64) NOT NULL,
				private_key_ciphertext TEXT NOT NULL,
				status VARCHAR(16) NOT NULL DEFAULT \'active\',
				created_at TIMESTAMPTZ NOT NULL,
				rotated_at TIMESTAMPTZ DEFAULT NULL,
				CONSTRAINT uniq_ecom_lic_sig_site_kid UNIQUE (site_id, kid)
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_lic_sig_site_status ON %s.ecommerce_license_signing_keys (site_id, status)', $q));
	}

	public function down(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_license_signing_keys', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_license_activations', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_licenses', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_license_policies', $q));
	}
}
