<?php

declare(strict_types=1);

namespace iikiti\CMS\Backup\Task;

use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

final class BackupPruneTaskProvider implements ScheduledTaskProviderInterface
{
	public function getKey(): string
	{
		return 'backup.prune';
	}

	public function getName(): string
	{
		return 'Prune expired backup snapshots (GFS + grace GC)';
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
		return [
			'destination' => ['type' => 'string', 'label' => 'Backup destination', 'default' => 'local'],
			'keepDaily' => ['type' => 'integer', 'label' => 'Daily snapshots to keep', 'default' => 7],
			'keepWeekly' => ['type' => 'integer', 'label' => 'Weekly snapshots to keep', 'default' => 4],
			'keepMonthly' => ['type' => 'integer', 'label' => 'Monthly snapshots to keep', 'default' => 12],
			'graceDays' => ['type' => 'integer', 'label' => 'Blob grace period (days)', 'default' => 7],
		];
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
