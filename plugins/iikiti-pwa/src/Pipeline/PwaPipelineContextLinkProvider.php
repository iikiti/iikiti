<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;

final class PwaPipelineContextLinkProvider implements PipelineContextLinkProviderInterface
{
	#[\Override]
	public function supports(string $contextType): bool
	{
		return 'pwa_hub' === $contextType;
	}

	/** @return array{label: string, path: string}|null */
	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		if ('pwa_hub' !== $contextType) {
			return null;
		}

		return [
			'label' => 'Manage PWA Pipelines',
			'path' => '#/pipelines?group=PWA%20%26%20Offline',
		];
	}
}
