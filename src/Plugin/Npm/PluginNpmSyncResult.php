<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Npm;

final readonly class PluginNpmSyncResult
{
	/**
	 * @param array<string, string> $requiredPackages
	 */
	public function __construct(
		public bool $mutated,
		public bool $pruned,
		public bool $dryRun,
		public array $requiredPackages,
		public string $message = '',
	) {
	}

	public function didMutate(): bool
	{
		return $this->mutated;
	}
}
