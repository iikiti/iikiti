<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20270101100000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add encrypted temporary email copy retention and per-attempt delivery tracking columns to comm_messages.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-communications migration requires PostgreSQL.');
		}

		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$prefix = '' !== $schemaName ? $schemaName.'.' : '';

		$columns = [
			'subject VARCHAR(255) DEFAULT NULL',
			'from_email VARCHAR(320) DEFAULT NULL',
			'from_name VARCHAR(255) DEFAULT NULL',
			'reply_to VARCHAR(320) DEFAULT NULL',
			'recipients_json JSONB DEFAULT NULL',
			'payload_encrypted TEXT DEFAULT NULL',
			'payload_expires_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL',
			'attempt_count INTEGER NOT NULL DEFAULT 0',
			'last_attempt_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL',
			'last_error_code VARCHAR(64) DEFAULT NULL',
			'last_provider_key VARCHAR(32) DEFAULT NULL',
			'parent_message_id BIGINT DEFAULT NULL',
		];

		foreach ($columns as $colDef) {
			$this->addSql(sprintf('ALTER TABLE %scomm_messages ADD COLUMN IF NOT EXISTS %s', $prefix, $colDef));
		}

		$this->addSql(sprintf(
			'CREATE INDEX IF NOT EXISTS idx_comm_messages_payload_expires_at ON %scomm_messages (payload_expires_at) WHERE payload_expires_at IS NOT NULL',
			$prefix,
		));
	}

	public function down(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-communications migration requires PostgreSQL.');
		}

		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$prefix = '' !== $schemaName ? $schemaName.'.' : '';

		$this->addSql(sprintf('DROP INDEX IF EXISTS %sidx_comm_messages_payload_expires_at', $prefix));

		foreach ([
			'subject',
			'from_email',
			'from_name',
			'reply_to',
			'recipients_json',
			'payload_encrypted',
			'payload_expires_at',
			'attempt_count',
			'last_attempt_at',
			'last_error_code',
			'last_provider_key',
			'parent_message_id',
		] as $col) {
			$this->addSql(sprintf('ALTER TABLE %scomm_messages DROP COLUMN IF EXISTS %s', $prefix, $col));
		}
	}
}
