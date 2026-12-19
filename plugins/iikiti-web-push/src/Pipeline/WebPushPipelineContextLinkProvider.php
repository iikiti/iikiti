<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;

final class WebPushPipelineContextLinkProvider implements PipelineContextLinkProviderInterface
{
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['web_push_hub', 'web_push_topic'], true);
	}

	/** @return array{label: string, path: string}|null */
	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		if ('web_push_hub' === $contextType) {
			return [
				'label' => 'Manage Web Push Pipelines',
				'path' => '#/pipelines?group=Web%20Push',
			];
		}

		if ('web_push_topic' === $contextType) {
			return [
				'label' => 'View Pipelines Using Topic',
				'path' => '#/pipelines?group=Web%20Push&topic='.rawurlencode($contextId),
			];
		}

		return null;
	}
}
