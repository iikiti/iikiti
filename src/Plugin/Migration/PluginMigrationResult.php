<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Migration;

final readonly class PluginMigrationResult
{
	/**
	 * @param list<string> $executedVersions
	 */
	public function __construct(
		public string $slug,
		public string $direction,
		public bool $dryRun,
		public array $executedVersions,
		public string $message = '',
	) {
	}

	public function didExecute(): bool
	{
		return [] !== $this->executedVersions;
	}
}
