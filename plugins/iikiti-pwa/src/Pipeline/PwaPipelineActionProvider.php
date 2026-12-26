<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;

final readonly class PwaPipelineActionProvider implements PipelineActionProviderInterface
{
	public const string ACTION_BUMP_CACHE_VERSION = 'iikiti-pwa.bump_cache_version';

	public function __construct(
		private BumpPwaCacheVersionActionHandler $bumpHandler,
	) {
	}

	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_BUMP_CACHE_VERSION,
				label: 'Bump PWA Offline Cache Version',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: PwaSettingsSchemaProvider::PLUGIN_SLUG,
				group: 'PWA & Offline',
				description: 'Increments the site PWA cacheVersion so browsers refresh precached and runtime offline entries.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [],
				outputSockets: [
					new PipelineSocketDefinition('cache_version', 'Cache Version', 'output', 'number'),
					new PipelineSocketDefinition('bumped', 'Bumped', 'output', 'boolean'),
					new PipelineSocketDefinition('status', 'Status', 'output', 'string'),
				],
				configSchema: [],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return self::ACTION_BUMP_CACHE_VERSION === $actionKey ? $this->bumpHandler : null;
	}
}
