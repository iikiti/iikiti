<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;

final class SyncPipelineProvider implements PipelineTriggerProviderInterface, PipelineActionProviderInterface
{
	public function getTriggers(): array
	{
		return [
			['key' => 'sync.promotion_applied', 'label' => 'Sync promotion applied', 'category' => 'sync'],
			['key' => 'sync.auto_completed', 'label' => 'Auto-sync cycle completed', 'category' => 'sync'],
			['key' => 'sync.auto_failed', 'label' => 'Auto-sync cycle failed', 'category' => 'sync'],
			['key' => 'sync.conflict_detected', 'label' => 'Sync conflict quarantined', 'category' => 'sync'],
			['key' => 'sync.circuit_breaker_tripped', 'label' => 'Sync circuit breaker tripped', 'category' => 'sync'],
		];
	}

	public function getActions(): array
	{
		return [
			['key' => 'sync.run_policy', 'label' => 'Run sync policy', 'category' => 'sync'],
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return null;
	}
}
