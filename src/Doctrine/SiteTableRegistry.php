<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine;

/**
 * Canonical registry of site-scoped base table names that use `site_{id}_*`
 * prefixing without a `site_id` column.
 */
final class SiteTableRegistry
{
	/** @var list<string> */
	public const CORE_TABLES = [
		'object_lookup',
		'objects',
		'object_identity',
		'object_properties',
		'content_revisions',
		'content_revision_heads',
		'audit_logs',
		'pipelines',
		'pipeline_versions',
		'pipeline_runs',
		'pipeline_run_steps',
		'pipeline_bindings',
		'notifications',
		'settings_revisions',
		'entity_references',
		'page_route_paths',
		'firewall_visitors',
		'firewall_ip_bans',
	];

	private const BASE_TABLE_PATTERN = '/^[a-z][a-z0-9_]*$/';

	/** @var array<string, true> */
	private array $tables = [];

	/** @param list<string> $additionalTables */
	public function __construct(array $additionalTables = [])
	{
		foreach (self::CORE_TABLES as $table) {
			$this->tables[$table] = true;
		}
		foreach ($additionalTables as $table) {
			$this->register($table);
		}
	}

	public function register(string $baseTable): void
	{
		self::assertValidBaseTable($baseTable);
		$this->tables[$baseTable] = true;
	}

	public function isSiteScoped(string $baseTable): bool
	{
		return isset($this->tables[$baseTable]);
	}

	/** @return list<string> */
	public function all(): array
	{
		return array_keys($this->tables);
	}

	public static function formatSiteTableName(string $baseTable, int $siteId): string
	{
		if ($siteId <= 0) {
			throw new \InvalidArgumentException('Site ID must be a positive integer.');
		}
		self::assertValidBaseTable($baseTable);

		return sprintf('site_%d_%s', $siteId, $baseTable);
	}

	public static function stripSitePrefix(string $tableName): string
	{
		return (string) preg_replace('/^site_\d+_/', '', $tableName);
	}

	public static function assertValidBaseTable(string $baseTable): void
	{
		if (1 !== preg_match(self::BASE_TABLE_PATTERN, $baseTable)) {
			throw new \InvalidArgumentException(sprintf('Invalid site-scoped base table name "%s".', $baseTable));
		}
	}
}
