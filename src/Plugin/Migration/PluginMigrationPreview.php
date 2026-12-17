<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Migration;

/**
 * Dry-run SQL preview of pending database migrations for a plugin.
 */
final readonly class PluginMigrationPreview
{
	/**
	 * @param list<string>                $pendingVersions
	 * @param array<string, list<string>> $statementsByVersion
	 */
	public function __construct(
		public string $slug,
		public string $namespace,
		public array $pendingVersions,
		public array $statementsByVersion,
		public bool $autoRunEnabled,
	) {
	}

	public function getTotalStatements(): int
	{
		$total = 0;
		foreach ($this->statementsByVersion as $statements) {
			$total += count($statements);
		}

		return $total;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'slug' => $this->slug,
			'namespace' => $this->namespace,
			'pendingVersions' => $this->pendingVersions,
			'statementsByVersion' => $this->statementsByVersion,
			'totalStatements' => $this->getTotalStatements(),
			'autoRunEnabled' => $this->autoRunEnabled,
		];
	}
}
