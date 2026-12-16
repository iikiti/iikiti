<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;

final class FormsPipelineContextLinkProvider implements PipelineContextLinkProviderInterface
{
	public function supports(string $contextType): bool
	{
		return 'form_definition' === $contextType;
	}

	/**
	 * @return array{label: string, path: string}|null
	 */
	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		if ('' === $contextId) {
			return null;
		}

		return [
			'label' => sprintf('Open Form #%s', $contextId),
			'path' => sprintf('/forms/edit?id=%s', rawurlencode($contextId)),
		];
	}
}
