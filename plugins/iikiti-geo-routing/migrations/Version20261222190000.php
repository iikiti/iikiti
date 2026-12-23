<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222190000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create geo_routing_rules table for iikiti-geo-routing plugin.';
	}

	public function up(Schema $schema): void
	{
		$this->addSql(<<<'SQL'
				CREATE TABLE geo_routing_rules (
					id BIGSERIAL NOT NULL,
					site_id BIGINT NOT NULL,
					name VARCHAR(120) NOT NULL,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					priority INTEGER NOT NULL DEFAULT 100,
					match_countries JSON NOT NULL DEFAULT '[]',
					match_regions JSON NOT NULL DEFAULT '[]',
					match_continents JSON NOT NULL DEFAULT '[]',
					match_eu BOOLEAN DEFAULT NULL,
					negate_geo BOOLEAN NOT NULL DEFAULT FALSE,
					path_pattern VARCHAR(512) NOT NULL DEFAULT '/',
					path_match_type VARCHAR(16) NOT NULL DEFAULT 'prefix',
					action_type VARCHAR(16) NOT NULL DEFAULT 'suggest',
					target_url VARCHAR(2048) DEFAULT NULL,
					status_code SMALLINT NOT NULL DEFAULT 302,
					suggested_locale VARCHAR(35) DEFAULT NULL,
					suggested_currency VARCHAR(3) DEFAULT NULL,
					banner_message VARCHAR(500) DEFAULT NULL,
					preserve_query_string BOOLEAN NOT NULL DEFAULT TRUE,
					created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
					updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
					PRIMARY KEY(id)
				)
			SQL);
		$this->addSql('CREATE INDEX idx_geo_routing_rules_site_active ON geo_routing_rules (site_id, enabled, priority, id)');
	}

	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE IF EXISTS geo_routing_rules');
	}
}
