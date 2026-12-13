<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213140000 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Create ecommerce_wishlists, ecommerce_wishlist_items, and ecommerce_back_in_stock_subscriptions tables.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_wishlists (
			id BIGSERIAL PRIMARY KEY,
			site_id BIGINT NOT NULL,
			user_id BIGINT DEFAULT NULL,
			guest_token_hash VARCHAR(64) DEFAULT NULL,
			name VARCHAR(120) NOT NULL DEFAULT \'Wishlist\',
			share_token_hash VARCHAR(64) DEFAULT NULL UNIQUE,
			is_public BOOLEAN NOT NULL DEFAULT FALSE,
			created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
		)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_wl_site_user ON ecommerce_wishlists (site_id, user_id)');
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_wl_site_guest ON ecommerce_wishlists (site_id, guest_token_hash)');

		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_wishlist_items (
			id BIGSERIAL PRIMARY KEY,
			wishlist_id BIGINT NOT NULL REFERENCES ecommerce_wishlists(id) ON DELETE CASCADE,
			product_id BIGINT NOT NULL,
			variant_id BIGINT NOT NULL,
			added_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			CONSTRAINT uniq_ecom_wl_item UNIQUE (wishlist_id, variant_id)
		)');

		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_back_in_stock_subscriptions (
			id BIGSERIAL PRIMARY KEY,
			site_id BIGINT NOT NULL,
			variant_id BIGINT NOT NULL,
			user_id BIGINT DEFAULT NULL,
			customer_email VARCHAR(191) NOT NULL,
			email_hash VARCHAR(64) NOT NULL,
			status VARCHAR(32) NOT NULL DEFAULT \'active\',
			consent_granted BOOLEAN NOT NULL DEFAULT FALSE,
			unsubscribe_token_hash VARCHAR(64) NOT NULL UNIQUE,
			created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			notified_at TIMESTAMPTZ DEFAULT NULL
		)');
		$this->addSql("CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_bis_active ON ecommerce_back_in_stock_subscriptions (site_id, variant_id, email_hash) WHERE status = 'active'");
		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_bis_lookup ON ecommerce_back_in_stock_subscriptions (site_id, variant_id, status)');
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE IF EXISTS ecommerce_back_in_stock_subscriptions');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_wishlist_items');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_wishlists');
	}
}
