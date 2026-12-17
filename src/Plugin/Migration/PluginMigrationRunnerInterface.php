<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Migration;

interface PluginMigrationRunnerInterface
{
	/**
	 * @return array{available: list<string>, executed: list<string>, pending: list<string>}
	 */
	public function getStatus(string $namespace, string $migrationsDir): array;

	/**
	 * @return list<string> executed version FQCNs
	 */
	public function migrateUp(string $namespace, string $migrationsDir, bool $dryRun = false): array;

	/**
	 * @return list<string> reverted version FQCNs
	 */
	public function migrateDown(string $namespace, string $migrationsDir, bool $dryRun = false): array;

	/**
	 * Run a dry-run up migration and return generated SQL statements grouped by version FQCN.
	 *
	 * @return array<string, list<string>>
	 */
	public function previewUp(string $namespace, string $migrationsDir): array;

	/**
	 * Revert only the specified executed version FQCNs within this plugin's namespace.
	 *
	 * @param list<string> $versions
	 *
	 * @return list<string> reverted version FQCNs
	 */
	public function migrateDownVersions(string $namespace, string $migrationsDir, array $versions, bool $dryRun = false): array;
}
