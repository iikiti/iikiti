<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Batch;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

final class AnonymousReportPruneTaskProvider implements ScheduledTaskProviderInterface
{
	public function getKey(): string
	{
		return 'telemetry.prune_rollups';
	}

	public function getName(): string
	{
		return 'Prune telemetry daily rollups';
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
		return ['maxAttempts' => 1];
	}

	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		yield new BatchMessage(
			key: 'prune',
			type: AnonymousReportPruneHandler::TYPE,
			payload: [],
			summary: 'Prune old telemetry daily rollups',
			idempotencyKey: 'telemetry_prune_rollups_'.gmdate('Y-m-d'),
		);
	}
}
