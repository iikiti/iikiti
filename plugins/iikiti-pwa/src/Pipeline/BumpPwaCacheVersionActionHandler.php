<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;

final readonly class BumpPwaCacheVersionActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private SettingsManager $settingsManager,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		if ($siteId <= 0 || !$this->activationChecker->isActive(PwaSettingsSchemaProvider::PLUGIN_SLUG, (string) $siteId)) {
			return PipelineNodeResult::continue([
				'cache_version' => 0,
				'bumped' => false,
				'status' => 'skipped_inactive',
			]);
		}

		$current = $this->settingsManager->read(SettingsScope::Site, $siteId, PwaSettingsSchemaProvider::NAMESPACE);
		$values = is_array($current['values'] ?? null) ? $current['values'] : [];
		$previousVersion = max(1, (int) ($values['cacheVersion'] ?? 1));
		$nextVersion = $previousVersion + 1;

		$result = $this->settingsManager->save(
			scope: SettingsScope::Site,
			targetId: $siteId,
			namespace: PwaSettingsSchemaProvider::NAMESPACE,
			incoming: ['cacheVersion' => $nextVersion],
			actor: null,
			note: 'pipeline:'.PwaPipelineActionProvider::ACTION_BUMP_CACHE_VERSION,
			requirePrecondition: false,
		);

		if (!$result['ok']) {
			return PipelineNodeResult::continue([
				'cache_version' => $previousVersion,
				'bumped' => false,
				'status' => 'validation_failed',
			]);
		}

		$this->pipelineDispatcher?->dispatch(
			siteId: $siteId,
			triggerKey: PwaPipelineTriggerProvider::TRIGGER_CACHE_VERSION_BUMPED,
			triggerPayload: [
				'site_id' => $siteId,
				'cache_version' => $nextVersion,
				'previous_version' => $previousVersion,
			],
		);

		return PipelineNodeResult::continue([
			'cache_version' => $nextVersion,
			'bumped' => true,
			'status' => 'bumped',
		]);
	}
}
