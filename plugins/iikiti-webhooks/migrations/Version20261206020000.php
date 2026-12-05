<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206020000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add event_filters JSONB column to webhook_subscriptions for per-form and metadata filtering.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Webhooks event_filters migration requires PostgreSQL.');
		}

		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$table = '' !== $schemaName ? $schemaName.'.webhook_subscriptions' : 'webhook_subscriptions';
		$this->addSql(sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS event_filters JSONB NOT NULL DEFAULT \'{}\'::jsonb', $table));
	}

	public function down(Schema $schema): void
	{
		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$table = '' !== $schemaName ? $schemaName.'.webhook_subscriptions' : 'webhook_subscriptions';
		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS event_filters', $table));
	}
}
