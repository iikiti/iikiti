<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Seeds the initially disabled opt-in `semantic-image-caption` digital asset
 * processing workflow definition owned by `iikiti-semantic-search`.
 */
final class Version20261129010000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Seed initially disabled semantic-image-caption digital asset workflow definition for iikiti-semantic-search.';
	}

	public function up(Schema $schema): void
	{
		$definitionsTable = $this->table('workflow_definitions');
		$versionsTable = $this->table('workflow_definition_versions');

		$graph = [
			'type' => 'workflow',
			'places' => ['pending', 'running', 'complete', 'failed', 'skipped'],
			'transitions' => [
				[
					'name' => 'start',
					'from' => ['pending', 'running', 'failed', 'skipped'],
					'to' => ['running'],
					'metadata' => [
						'navigation' => 'forward',
						'assetOperation' => 'start',
						'incrementAttempts' => true,
						'clearLastError' => true,
					],
				],
				[
					'name' => 'complete',
					'from' => ['running'],
					'to' => ['complete'],
					'metadata' => [
						'assetOperation' => 'complete',
						'clearLastError' => true,
					],
				],
				[
					'name' => 'fail',
					'from' => ['running'],
					'to' => ['failed'],
					'metadata' => [
						'assetOperation' => 'fail',
						'setLastError' => true,
					],
				],
				[
					'name' => 'skip',
					'from' => ['running'],
					'to' => ['skipped'],
					'metadata' => [
						'assetOperation' => 'skip',
						'clearLastError' => true,
					],
				],
			],
			'initialPlaces' => ['pending'],
			'finalPlaces' => ['complete'],
			'metadata' => [
				'policyKey' => 'core.asset_processor',
				'assetProcessor' => [
					'processorKey' => 'semantic_image_caption',
					'mimePattern' => 'image/*',
					'conditions' => (object) [],
					'options' => [],
					'allSites' => true,
				],
			],
		];

		$graphJson = json_encode($graph, JSON_THROW_ON_ERROR);
		$sourceHash = hash('sha256', $graphJson);

		$this->addSql(
			sprintf(
				"INSERT INTO %s (workflow_key, name, owner_type, owner_key, current_version, is_enabled, is_archived, lock_version, created_at, updated_at) VALUES (:workflow_key, :name, 'plugin', 'iikiti-semantic-search', 1, false, false, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP) ON CONFLICT (owner_type, owner_key, workflow_key) DO NOTHING",
				$definitionsTable,
			),
			[
				'workflow_key' => 'semantic-image-caption',
				'name' => 'Semantic Image Captioning (Opt-In)',
			],
		);

		$this->addSql(
			sprintf(
				"INSERT INTO %s (definition_id, version, graph, policy_key, source_hash, created_by_user_id, created_at) SELECT d.id, 1, CAST(:graph AS JSON), 'core.asset_processor', :source_hash, NULL, CURRENT_TIMESTAMP FROM %s d WHERE d.owner_type = 'plugin' AND d.owner_key = 'iikiti-semantic-search' AND d.workflow_key = :workflow_key ON CONFLICT (definition_id, version) DO NOTHING",
				$versionsTable,
				$definitionsTable,
			),
			[
				'graph' => $graphJson,
				'source_hash' => $sourceHash,
				'workflow_key' => 'semantic-image-caption',
			],
		);
	}

	public function down(Schema $schema): void
	{
		$definitions = $this->table('workflow_definitions');
		$versions = $this->table('workflow_definition_versions');
		$instances = $this->table('workflow_instances');

		$this->addSql(
			sprintf(
				"DELETE FROM %s wd WHERE wd.owner_type = 'plugin' AND wd.owner_key = 'iikiti-semantic-search' AND wd.workflow_key = 'semantic-image-caption' AND NOT EXISTS (SELECT 1 FROM %s wi INNER JOIN %s wv ON wv.id = wi.definition_version_id WHERE wv.definition_id = wd.id)",
				$definitions,
				$instances,
				$versions,
			),
		);
	}

	private function table(string $name): string
	{
		$quotedName = $this->connection->quoteSingleIdentifier($name);
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (!is_string($schema) || '' === trim($schema)) {
			return $quotedName;
		}
		$trimmedSchema = trim($schema);
		if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $trimmedSchema)) {
			throw new \InvalidArgumentException(sprintf('Invalid DB_SCHEMA identifier "%s".', $trimmedSchema));
		}

		return $this->connection->quoteSingleIdentifier($trimmedSchema).'.'.$quotedName;
	}
}
