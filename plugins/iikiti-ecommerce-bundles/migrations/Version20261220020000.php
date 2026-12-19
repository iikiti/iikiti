<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261220020000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create product bundle, slot, component, cart selection, order snapshot, merchandising rule, and upsell offer token tables.';
	}

	public function up(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_bundles (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				product_id BIGINT NOT NULL REFERENCES %s.object_identity(id) ON DELETE CASCADE,
				variant_id BIGINT NOT NULL REFERENCES %s.ecommerce_product_variants(id) ON DELETE CASCADE,
				bundle_type VARCHAR(32) NOT NULL,
				pricing_mode VARCHAR(32) NOT NULL,
				discount_bps INTEGER NOT NULL DEFAULT 0,
				discount_minor BIGINT NOT NULL DEFAULT 0,
				min_total_items INTEGER DEFAULT NULL,
				max_total_items INTEGER DEFAULT NULL,
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				created_at TIMESTAMPTZ NOT NULL,
				updated_at TIMESTAMPTZ NOT NULL
			)',
			$q,
			$q,
			$q,
		));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_bundle_site_variant ON %s.ecommerce_bundles (site_id, variant_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bundle_site_product ON %s.ecommerce_bundles (site_id, product_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bundle_site_enabled ON %s.ecommerce_bundles (site_id, enabled)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_bundle_slots (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				bundle_id BIGINT NOT NULL REFERENCES %s.ecommerce_bundles(id) ON DELETE CASCADE,
				title VARCHAR(191) NOT NULL,
				position INTEGER NOT NULL DEFAULT 0,
				min_select INTEGER NOT NULL DEFAULT 1,
				max_select INTEGER NOT NULL DEFAULT 1,
				required BOOLEAN NOT NULL DEFAULT TRUE
			)',
			$q,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bundle_slot_bundle ON %s.ecommerce_bundle_slots (bundle_id, position)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_bundle_components (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				bundle_id BIGINT NOT NULL REFERENCES %s.ecommerce_bundles(id) ON DELETE CASCADE,
				slot_id BIGINT DEFAULT NULL REFERENCES %s.ecommerce_bundle_slots(id) ON DELETE CASCADE,
				component_variant_id BIGINT NOT NULL REFERENCES %s.ecommerce_product_variants(id) ON DELETE RESTRICT,
				quantity INTEGER NOT NULL DEFAULT 1,
				default_selected BOOLEAN NOT NULL DEFAULT FALSE,
				price_override_minor BIGINT DEFAULT NULL,
				position INTEGER NOT NULL DEFAULT 0
			)',
			$q,
			$q,
			$q,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bundle_comp_bundle ON %s.ecommerce_bundle_components (bundle_id, position)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bundle_comp_slot ON %s.ecommerce_bundle_components (slot_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_bundle_comp_variant ON %s.ecommerce_bundle_components (site_id, component_variant_id)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_cart_bundle_selections (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				cart_id BIGINT NOT NULL REFERENCES %s.ecommerce_carts(id) ON DELETE CASCADE,
				cart_item_id BIGINT DEFAULT NULL REFERENCES %s.ecommerce_cart_items(id) ON DELETE CASCADE,
				bundle_id BIGINT NOT NULL REFERENCES %s.ecommerce_bundles(id) ON DELETE RESTRICT,
				bundle_variant_id BIGINT NOT NULL,
				quantity INTEGER NOT NULL DEFAULT 1,
				selected_components_json JSONB NOT NULL,
				unit_discount_minor BIGINT NOT NULL DEFAULT 0,
				created_at TIMESTAMPTZ NOT NULL,
				updated_at TIMESTAMPTZ NOT NULL
			)',
			$q,
			$q,
			$q,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_cart_bundle_cart ON %s.ecommerce_cart_bundle_selections (site_id, cart_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_cart_bundle_item ON %s.ecommerce_cart_bundle_selections (cart_item_id)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_order_bundle_snapshots (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				order_id BIGINT NOT NULL REFERENCES %s.ecommerce_orders(id) ON DELETE CASCADE,
				order_item_id BIGINT NOT NULL,
				bundle_id BIGINT NOT NULL,
				bundle_variant_id BIGINT NOT NULL,
				bundle_quantity INTEGER NOT NULL,
				components_json JSONB NOT NULL,
				inventory_state VARCHAR(32) NOT NULL DEFAULT \'reserved\',
				created_at TIMESTAMPTZ NOT NULL,
				updated_at TIMESTAMPTZ NOT NULL
			)',
			$q,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_order_bundle_order ON %s.ecommerce_order_bundle_snapshots (site_id, order_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_order_bundle_item ON %s.ecommerce_order_bundle_snapshots (order_item_id)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_merchandising_rules (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				name VARCHAR(191) NOT NULL,
				placement VARCHAR(32) NOT NULL,
				offer_type VARCHAR(32) NOT NULL,
				priority INTEGER NOT NULL DEFAULT 0,
				conditions_json JSONB NOT NULL,
				target_variant_ids_json JSONB NOT NULL,
				discount_bps INTEGER NOT NULL DEFAULT 0,
				max_recommendations INTEGER NOT NULL DEFAULT 4,
				headline VARCHAR(191) NOT NULL DEFAULT \'\',
				cta_label VARCHAR(96) NOT NULL DEFAULT \'Add\',
				enabled BOOLEAN NOT NULL DEFAULT TRUE,
				starts_at TIMESTAMPTZ DEFAULT NULL,
				ends_at TIMESTAMPTZ DEFAULT NULL,
				created_at TIMESTAMPTZ NOT NULL,
				updated_at TIMESTAMPTZ NOT NULL
			)',
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_merch_rule_lookup ON %s.ecommerce_merchandising_rules (site_id, placement, enabled, priority)', $q));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s.ecommerce_upsell_offers (
				id BIGSERIAL PRIMARY KEY,
				site_id BIGINT NOT NULL,
				rule_id BIGINT NOT NULL REFERENCES %s.ecommerce_merchandising_rules(id) ON DELETE CASCADE,
				placement VARCHAR(32) NOT NULL,
				source_order_id BIGINT DEFAULT NULL,
				cart_id BIGINT DEFAULT NULL,
				target_variant_id BIGINT NOT NULL,
				discount_bps INTEGER NOT NULL DEFAULT 0,
				token_hash VARCHAR(64) NOT NULL,
				expires_at TIMESTAMPTZ NOT NULL,
				accepted_at TIMESTAMPTZ DEFAULT NULL,
				created_order_id BIGINT DEFAULT NULL,
				created_at TIMESTAMPTZ NOT NULL
			)',
			$q,
			$q,
		));
		$this->addSql(sprintf('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_upsell_offer_token ON %s.ecommerce_upsell_offers (site_id, token_hash)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_upsell_offer_cart ON %s.ecommerce_upsell_offers (site_id, cart_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_upsell_offer_order ON %s.ecommerce_upsell_offers (site_id, source_order_id)', $q));
	}

	public function down(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_upsell_offers', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_merchandising_rules', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_order_bundle_snapshots', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_cart_bundle_selections', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_bundle_components', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_bundle_slots', $q));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_bundles', $q));
	}
}
