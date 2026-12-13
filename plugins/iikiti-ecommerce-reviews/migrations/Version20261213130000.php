<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213130000 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Create ecommerce_product_review_meta and ecommerce_product_rating_summary tables.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_product_review_meta (
			id BIGSERIAL PRIMARY KEY,
			site_id BIGINT NOT NULL,
			comment_id BIGINT NOT NULL,
			product_id BIGINT NOT NULL,
			author_key VARCHAR(64) NOT NULL,
			rating SMALLINT NOT NULL CHECK (rating BETWEEN 1 AND 5),
			title VARCHAR(191) DEFAULT NULL,
			verified_buyer BOOLEAN NOT NULL DEFAULT FALSE,
			verified_order_id BIGINT DEFAULT NULL,
			helpful_count INT NOT NULL DEFAULT 0,
			created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			CONSTRAINT uniq_ecom_review_comment UNIQUE (comment_id),
			CONSTRAINT uniq_ecom_review_site_product_author UNIQUE (site_id, product_id, author_key)
		)');

		$this->addSql('CREATE INDEX IF NOT EXISTS idx_ecom_reviews_site_product ON ecommerce_product_review_meta (site_id, product_id, verified_buyer)');

		$this->addSql('CREATE TABLE IF NOT EXISTS ecommerce_product_rating_summary (
			site_id BIGINT NOT NULL,
			product_id BIGINT NOT NULL,
			approved_count INT NOT NULL DEFAULT 0,
			verified_count INT NOT NULL DEFAULT 0,
			rating_sum INT NOT NULL DEFAULT 0,
			average_rating NUMERIC(3,2) NOT NULL DEFAULT 0.00,
			histogram_json JSONB NOT NULL DEFAULT \'{}\'::jsonb,
			updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
			PRIMARY KEY (site_id, product_id)
		)');
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE IF EXISTS ecommerce_product_rating_summary');
		$this->addSql('DROP TABLE IF EXISTS ecommerce_product_review_meta');
	}
}
