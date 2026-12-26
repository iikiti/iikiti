<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;

final class PwaPipelineTriggerProvider implements PipelineTriggerProviderInterface
{
	public const string TRIGGER_CACHE_VERSION_BUMPED = 'iikiti-pwa.cache_version_bumped';

	#[\Override]
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_CACHE_VERSION_BUMPED,
				label: 'PWA Cache Version Bumped',
				pluginSlug: PwaSettingsSchemaProvider::PLUGIN_SLUG,
				group: 'PWA & Offline',
				description: 'Fires after a site bumps its PWA offline cache version.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('cache_version', 'Cache Version', 'output', 'number'),
					new PipelineSocketDefinition('previous_version', 'Previous Version', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}
}
