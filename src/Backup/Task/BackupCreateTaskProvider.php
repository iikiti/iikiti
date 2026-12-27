<?php

declare(strict_types=1);

namespace iikiti\CMS\Backup\Task;

use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

final class BackupCreateTaskProvider implements ScheduledTaskProviderInterface
{
	public function getKey(): string
	{
		return 'backup.create';
	}

	public function getName(): string
	{
		return 'Create encrypted DB + DAM backup snapshot';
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
			'destination' => [
				'type' => 'string',
				'label' => 'Backup destination',
				'default' => 'local',
			],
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
