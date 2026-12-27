<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Batch;

use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

final class SyncTombstonePruneTaskProvider implements ScheduledTaskProviderInterface
{
	public function getKey(): string
	{
		return 'sync.tombstones.prune';
	}

	public function getName(): string
	{
		return 'Prune expired iikiti-sync tombstones';
	}

	public function getScope(): string
	{
		return 'global';
	}

	public function allowsOverlap(): bool
	{
		return false;
	}

	public function getOptionsSchema(): array
	{
		return [];
	}

	public function validateOptions(array $options): array
	{
		return [];
	}

	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return ['type' => $this->getKey(), 'site_id' => 0];
	}

	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		return [];
	}
}
