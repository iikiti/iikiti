<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261206080000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create form_spam_identifiers and form_spam_identifier_submissions tables for HMAC-indexed spam email/phone matching.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('iikiti-forms migration requires PostgreSQL.');
		}

		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'id BIGSERIAL PRIMARY KEY, '.
			'site_id BIGINT NOT NULL, '.
			'kind VARCHAR(16) NOT NULL, '.
			'value_hash VARCHAR(64) NOT NULL, '.
			'masked_hint VARCHAR(64) DEFAULT NULL, '.
			'source VARCHAR(16) NOT NULL DEFAULT \'submission\', '.
			'hit_count INTEGER NOT NULL DEFAULT 1, '.
			'last_matched_at TIMESTAMPTZ DEFAULT NULL, '.
			'created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), '.
			'CONSTRAINT uq_fsi_site_kind_hash UNIQUE (site_id, kind, value_hash)'.
			')',
			$q('form_spam_identifiers'),
		));

		$this->addSql(sprintf(
			'CREATE TABLE IF NOT EXISTS %s ('.
			'identifier_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'submission_id BIGINT NOT NULL REFERENCES %s (id) ON DELETE CASCADE, '.
			'PRIMARY KEY (identifier_id, submission_id)'.
			')',
			$q('form_spam_identifier_submissions'),
			$q('form_spam_identifiers'),
			$q('form_submissions'),
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_fsis_submission ON %s (submission_id)', $q('form_spam_identifier_submissions')));
	}

	public function down(Schema $schema): void
	{
		$s = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $s ? $s.'.'.$t : $t;

		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('form_spam_identifier_submissions')));
		$this->addSql(sprintf('DROP TABLE IF EXISTS %s', $q('form_spam_identifiers')));
	}
}
