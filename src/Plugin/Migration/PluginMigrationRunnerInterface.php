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
}
