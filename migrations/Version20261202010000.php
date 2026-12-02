<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Content\Publishing\ContentPublishingGraphFactory;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Adds atomic lease-claim column `schedule_claimed_until` to `content_publishing_states`
 * and upgrades core `content_publishing` / `content_publishing_direct` workflow versions
 * with the in-place `reschedule` transition when their graph hash has changed.
 */
final class Version20261202010000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add schedule_claimed_until lease column and upgrade core content publishing workflow graphs with reschedule transition.';
	}

	public function up(Schema $schema): void
	{
		if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			throw new \RuntimeException('Editorial publishing migrations require PostgreSQL.');
		}

		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$states = $this->qualifiedTable($schemaName, 'content_publishing_states');
		$definitions = $this->qualifiedTable($schemaName, 'workflow_definitions');
		$versions = $this->qualifiedTable($schemaName, 'workflow_definition_versions');

		$this->addSql(sprintf(
			'ALTER TABLE %s ADD COLUMN IF NOT EXISTS schedule_claimed_until TIMESTAMPTZ DEFAULT NULL',
			$states,
		));

		$graphs = [
			ContentPublishingGraphFactory::WORKFLOW_KEY => ContentPublishingGraphFactory::editorialGraph(),
			ContentPublishingGraphFactory::DIRECT_WORKFLOW_KEY => ContentPublishingGraphFactory::directGraph(),
		];

		foreach ($graphs as $workflowKey => $graph) {
			$graphJson = json_encode($graph, JSON_THROW_ON_ERROR);
			$hash = hash('sha256', $graphJson);

			$this->addSql(sprintf(
				'WITH updated_defs AS ('.
				'UPDATE %s d SET current_version = d.current_version + 1, updated_at = CURRENT_TIMESTAMP '.
				'FROM %s v '.
				"WHERE d.owner_type = 'core' AND d.owner_key = 'core' AND d.workflow_key = %s ".
				'AND v.definition_id = d.id AND v.version = d.current_version AND v.source_hash IS DISTINCT FROM %s '.
				'RETURNING d.id, d.current_version'.
				') '.
				'INSERT INTO %s (definition_id, version, graph, policy_key, source_hash, created_at) '.
				'SELECT id, current_version, %s::jsonb, %s, %s, CURRENT_TIMESTAMP FROM updated_defs '.
				'ON CONFLICT (definition_id, version) DO NOTHING',
				$definitions,
				$versions,
				$this->connection->quote($workflowKey),
				$this->connection->quote($hash),
				$versions,
				$this->connection->quote($graphJson),
				$this->connection->quote(ContentPublishingGraphFactory::POLICY_KEY),
				$this->connection->quote($hash),
			));
		}
	}

	public function down(Schema $schema): void
	{
		$schemaName = (new ObjectLookupViewBuilder())->resolveSchemaName($this->connection);
		$states = $this->qualifiedTable($schemaName, 'content_publishing_states');

		$this->addSql(sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS schedule_claimed_until', $states));
	}

	private function qualifiedTable(string $schemaName, string $table): string
	{
		return $this->connection->quoteIdentifier($schemaName).'.'.$this->connection->quoteIdentifier($table);
	}
}
