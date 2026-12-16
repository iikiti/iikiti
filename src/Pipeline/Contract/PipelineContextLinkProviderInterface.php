<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.pipeline.context_link_provider')]
interface PipelineContextLinkProviderInterface
{
	public function supports(string $contextType): bool;

	/**
	 * @return array{label: string, path: string}|null
	 */
	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array;
}
