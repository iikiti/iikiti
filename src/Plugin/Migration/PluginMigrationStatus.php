<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Migration;

final readonly class PluginMigrationStatus
{
	/**
	 * @param list<string> $available
	 * @param list<string> $executed
	 * @param list<string> $pending
	 */
	public function __construct(
		public string $slug,
		public string $namespace,
		public array $available,
		public array $executed,
		public array $pending,
	) {
	}

	public function hasPending(): bool
	{
		return [] !== $this->pending;
	}
}
