<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261220112000 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Create standalone operational tables for live shipping carrier configs, shipping labels, and tracking events.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_carrier_configs (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					carrier_code VARCHAR(64) NOT NULL,
					enabled BOOLEAN NOT NULL DEFAULT FALSE,
					environment VARCHAR(16) NOT NULL DEFAULT 'sandbox',
					fallback_policy VARCHAR(32) NOT NULL DEFAULT 'graceful_fallback',
					default_label_format VARCHAR(8) NOT NULL DEFAULT 'pdf',
					default_parcel_json JSONB NOT NULL DEFAULT '{}'::jsonb,
					origin_address_json JSONB DEFAULT NULL,
					allowed_services_json JSONB NOT NULL DEFAULT '[]'::jsonb,
					rate_markup_minor INTEGER NOT NULL DEFAULT 0,
					rate_markup_bps INTEGER NOT NULL DEFAULT 0,
					label_retention_days INTEGER NOT NULL DEFAULT 90,
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_carrier_cfg_site_code UNIQUE (site_id, carrier_code)
				)
				SQL,
			$qSchema,
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_shipping_labels (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					shipment_id BIGINT NOT NULL,
					order_id BIGINT NOT NULL,
					carrier_code VARCHAR(64) NOT NULL,
					service_code VARCHAR(96) DEFAULT NULL,
					external_shipment_id VARCHAR(191) DEFAULT NULL,
					external_rate_id VARCHAR(191) DEFAULT NULL,
					tracking_number VARCHAR(191) DEFAULT NULL,
					tracking_url VARCHAR(512) DEFAULT NULL,
					label_format VARCHAR(8) NOT NULL DEFAULT 'pdf',
					storage_path VARCHAR(512) DEFAULT NULL,
					sha256_hash VARCHAR(64) DEFAULT NULL,
					file_size_bytes INTEGER NOT NULL DEFAULT 0,
					cost_minor BIGINT NOT NULL DEFAULT 0,
					currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
					state VARCHAR(32) NOT NULL DEFAULT 'purchased',
					purchased_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					voided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
				)
				SQL,
			$qSchema,
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_ecom_ship_label_shipment ON %s.ecommerce_shipping_labels (site_id, shipment_id)',
			$qSchema,
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_ecom_ship_label_tracking ON %s.ecommerce_shipping_labels (site_id, tracking_number)',
			$qSchema,
		));

		$this->addSql(sprintf(
			<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.ecommerce_shipping_tracking_events (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					shipment_id BIGINT DEFAULT NULL,
					carrier_code VARCHAR(64) NOT NULL,
					tracking_number VARCHAR(191) NOT NULL,
					external_event_id VARCHAR(191) NOT NULL,
					status VARCHAR(32) NOT NULL,
					raw_status VARCHAR(128) DEFAULT NULL,
					message VARCHAR(255) DEFAULT NULL,
					location VARCHAR(191) DEFAULT NULL,
					occurred_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_ecom_ship_track_dedup UNIQUE (site_id, carrier_code, external_event_id)
				)
				SQL,
			$qSchema,
		));
		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_ecom_ship_track_shipment ON %s.ecommerce_shipping_tracking_events (site_id, shipment_id, occurred_at)',
			$qSchema,
		));
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_shipping_tracking_events', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_shipping_labels', $qSchema));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s.ecommerce_carrier_configs', $qSchema));
	}
}
